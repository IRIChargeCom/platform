<?php
/**
 * Business Logic Service for Virtual Staging Warehouses ("انبار مجازی کنارگذاری / سبد ارسال").
 *
 * Keeps sellable inventory strictly isolated (`is_sellable = 0`, `is_staging = 1`),
 * resolves dynamic staging routing per flow type (`EXPRESS`, `NORMAL`, `FBM`, `MANUAL`),
 * and maintains both `oms_units.staging_location_id` + `staging_warehouse_movements` ledger.
 */

require_once __DIR__ . '/../repositories/StagingWarehouseRepository.php';
require_once __DIR__ . '/oms/OmsDb.php';
require_once __DIR__ . '/oms/OmsExceptions.php';

class StagingWarehouseService
{
    public const MOVEMENT_IN            = 'STAGING_IN';
    public const MOVEMENT_OUT_HANDOVER  = 'STAGING_OUT_HANDOVER';
    public const MOVEMENT_RETURN_CANCEL = 'STAGING_RETURN_CANCEL';
    public const MOVEMENT_RETURN_SUB    = 'STAGING_RETURN_SUB';
    public const MOVEMENT_MANUAL_OUT    = 'STAGING_MANUAL_OUT';

    private const VALID_FLOW_TYPES = ['EXPRESS', 'NORMAL', 'FBM', 'MANUAL'];
    private const VALID_MOVEMENT_TYPES = [
        self::MOVEMENT_IN,
        self::MOVEMENT_OUT_HANDOVER,
        self::MOVEMENT_RETURN_CANCEL,
        self::MOVEMENT_RETURN_SUB,
        self::MOVEMENT_MANUAL_OUT,
    ];

    private PDO $db;
    private StagingWarehouseRepository $repo;

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->repo = new StagingWarehouseRepository($db);
    }

    /**
     * Load normalized staging routing config (`system_settings.staging_routing`).
     */
    public function getRoutingConfig(): array
    {
        $warehouses = $this->repo->getStagingWarehouses(true);
        if (empty($warehouses)) {
            $warehouses = $this->repo->getStagingWarehouses(false);
        }
        $fallbackId = !empty($warehouses) ? (int) $warehouses[0]['id'] : 0;

        $raw = $this->repo->getRoutingSettingsRaw() ?? [];
        $defaultId = (int) ($raw['default_staging_location_id'] ?? $fallbackId);
        if ($defaultId <= 0 || !$this->repo->getStagingWarehouseById($defaultId)) {
            $defaultId = $fallbackId;
        }

        $expressId = isset($raw['express_staging_location_id']) && (int) $raw['express_staging_location_id'] > 0
            ? (int) $raw['express_staging_location_id']
            : null;
        if ($expressId !== null && !$this->repo->getStagingWarehouseById($expressId)) {
            $expressId = null;
        }

        $normalId = isset($raw['normal_staging_location_id']) && (int) $raw['normal_staging_location_id'] > 0
            ? (int) $raw['normal_staging_location_id']
            : null;
        if ($normalId !== null && !$this->repo->getStagingWarehouseById($normalId)) {
            $normalId = null;
        }

        $staleHours = isset($raw['stale_warning_hours']) ? (int) $raw['stale_warning_hours'] : 24;
        $staleHours = max(1, min(720, $staleHours));

        return [
            'default_staging_location_id' => $defaultId,
            'express_staging_location_id' => $expressId,
            'normal_staging_location_id'  => $normalId,
            'stale_warning_hours'         => $staleHours,
        ];
    }

    /**
     * Save updated routing settings after validating staging locations.
     */
    public function saveRoutingConfig(array $input): array
    {
        $defaultId = (int) ($input['default_staging_location_id'] ?? 0);
        $expressId = isset($input['express_staging_location_id']) && $input['express_staging_location_id'] !== '' && $input['express_staging_location_id'] !== null
            ? (int) $input['express_staging_location_id']
            : null;
        $normalId = isset($input['normal_staging_location_id']) && $input['normal_staging_location_id'] !== '' && $input['normal_staging_location_id'] !== null
            ? (int) $input['normal_staging_location_id']
            : null;
        $staleHours = isset($input['stale_warning_hours']) ? (int) $input['stale_warning_hours'] : 24;

        $defWh = $defaultId > 0 ? $this->repo->getStagingWarehouseById($defaultId) : null;
        if (!$defWh || (int) $defWh['is_active'] !== 1) {
            throw new OmsValidationException('انبار کنارگذاری پیش‌فرض نامعتبر یا غیرفعال است.');
        }

        if ($expressId !== null) {
            $expWh = $this->repo->getStagingWarehouseById($expressId);
            if (!$expWh || (int) $expWh['is_active'] !== 1) {
                throw new OmsValidationException('انبار کنارگذاری اختصاصی اکسپرس نامعتبر است.');
            }
        }
        if ($normalId !== null) {
            $normWh = $this->repo->getStagingWarehouseById($normalId);
            if (!$normWh || (int) $normWh['is_active'] !== 1) {
                throw new OmsValidationException('انبار کنارگذاری اختصاصی ارسال به انبار (Normal) نامعتبر است.');
            }
        }

        $staleHours = max(1, min(720, $staleHours));
        $saved = $this->repo->saveRoutingSettings([
            'default_staging_location_id' => $defaultId,
            'express_staging_location_id' => $expressId,
            'normal_staging_location_id'  => $normalId,
            'stale_warning_hours'         => $staleHours,
        ]);

        return [
            'staging_routing' => $saved,
            'message' => 'تنظیمات مسیریابی انبارهای کنارگذاری با موفقیت ذخیره شد.',
        ];
    }

    /**
     * Create a new virtual staging warehouse (`is_staging = 1, is_sellable = 0`).
     */
    public function createStagingWarehouse(array $input): array
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $name = trim((string) ($input['name'] ?? ''));

        if (!preg_match('/^[A-Z0-9_-]{2,30}$/', $code)) {
            throw new OmsValidationException('کد انبار واسط باید ۲ تا ۳۰ کاراکتر انگلیسی، عدد یا خط تیره باشد (مثال: STG-2).');
        }
        if ($name === '') {
            throw new OmsValidationException('نام فارسی انبار کنارگذاری الزامی است.');
        }
        if ($this->repo->getLocationByCode($code) !== null) {
            throw new OmsDomainException("کد انبار «{$code}» قبلاً در سیستم ثبت شده است.", 409, 'DUPLICATE_STAGING_CODE');
        }

        $created = $this->repo->createStagingWarehouse($code, $name);
        return [
            'warehouse' => $created,
            'message'   => "انبار مجازی «{$name} ({$code})» با موفقیت ایجاد شد.",
        ];
    }

    /**
     * Resolve target staging location ID for a flow type (`EXPRESS` | `NORMAL` | `FBM` | `MANUAL`).
     */
    public function resolveStagingLocationId(string $flowType): int
    {
        $flow = $this->normalizeFlowType($flowType);
        $cfg = $this->getRoutingConfig();

        $resolved = $cfg['default_staging_location_id'];
        if ($flow === 'NORMAL' && !empty($cfg['normal_staging_location_id'])) {
            $resolved = (int) $cfg['normal_staging_location_id'];
        } elseif (in_array($flow, ['EXPRESS', 'FBM', 'MANUAL'], true) && !empty($cfg['express_staging_location_id'])) {
            $resolved = (int) $cfg['express_staging_location_id'];
        }

        if ($resolved <= 0) {
            throw new OmsDomainException('هیچ انبار کنارگذاری فعالی یافت نشد. لطفاً مایگریشن ۰۱۹ را اجرا کنید.', 500, 'STAGING_LOCATION_MISSING');
        }
        return $resolved;
    }

    /**
     * Move a picked/packed unit INTO virtual staging (`STAGING_IN`).
     * Idempotent by `idempotency_key` AND guarded against double-staging on `oms_units.staging_location_id`.
     */
    public function recordStagingIn(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $sku = trim((string) ($params['sku'] ?? ''));
        $flowType = $this->normalizeFlowType((string) ($params['flow_type'] ?? 'EXPRESS'));
        $sourceLocId = isset($params['source_location_id']) && (int) $params['source_location_id'] > 0
            ? (int) $params['source_location_id']
            : null;
        $explicitStgId = isset($params['staging_location_id']) && (int) $params['staging_location_id'] > 0
            ? (int) $params['staging_location_id']
            : null;
        $orderNumber = isset($params['order_number']) ? trim((string) $params['order_number']) : null;
        $actorId = !empty($params['actor_id']) ? (int) $params['actor_id'] : null;
        $actorUsername = isset($params['actor_username']) ? trim((string) $params['actor_username']) : null;
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));
        $revBerelianBatchId = !empty($params['reversed_berelian_batch_id']) ? (int) $params['reversed_berelian_batch_id'] : null;
        $allowRestageSameUnit = !empty($params['allow_restage']);

        if ($unitId <= 0 || $sku === '') {
            throw new OmsValidationException('unit_id and sku are required for STAGING_IN.');
        }

        if ($idempotencyKey !== '') {
            $existing = $this->repo->findMovementByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                return ['idempotent_replay' => true, 'movement' => $existing];
            }
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $sku,
            $flowType,
            $sourceLocId,
            $explicitStgId,
            $orderNumber,
            $actorId,
            $actorUsername,
            $note,
            $idempotencyKey,
            $allowRestageSameUnit
        ): array {
            if ($idempotencyKey !== '') {
                $existing = $this->repo->findMovementByIdempotencyKey($idempotencyKey);
                if ($existing !== null) {
                    return ['idempotent_replay' => true, 'movement' => $existing];
                }
            }

            $unit = $this->repo->lockUnit($unitId);
            if (!$unit) {
                throw new OmsNotFoundException("واحد #{$unitId} یافت نشد.");
            }

            // Prevent duplicate STAGING_IN if unit is already staged (e.g. Normal staged first, printed later)
            if (!$allowRestageSameUnit && !empty($unit['staging_location_id'])) {
                return [
                    'idempotent_replay' => true,
                    'staging_location_id' => (int) $unit['staging_location_id'],
                    'movement' => null,
                ];
            }

            $stagingLocId = $explicitStgId ?: $this->resolveStagingLocationId($flowType);
            $stgWh = $this->repo->getStagingWarehouseById($stagingLocId);
            if (!$stgWh) {
                throw new OmsValidationException("انبار کنارگذاری #{$stagingLocId} یافت نشد.");
            }

            $effSourceId = $sourceLocId ?: (!empty($unit['source_location_id']) ? (int) $unit['source_location_id'] : null);
            $effOrderNum = ($orderNumber !== null && $orderNumber !== '') ? $orderNumber : ($unit['order_number'] ?? null);
            $meta = $this->repo->getVariantMeta($sku);
            $now = self::tehranNow();

            $movId = $this->repo->insertMovement([
                'staging_location_id' => $stagingLocId,
                'source_location_id'  => $effSourceId,
                'unit_id'             => $unitId,
                'order_number'        => $effOrderNum,
                'flow_type'           => $flowType,
                'sku'                 => $sku,
                'product_name'        => $meta['full_name'],
                'size'                => $meta['size'],
                'quantity'            => 1,
                'movement_type'       => self::MOVEMENT_IN,
                'actor_id'            => $actorId,
                'actor_username'      => $actorUsername,
                'note'                => $note ?: "کنارگذاری کالا در {$stgWh['name']}",
                'idempotency_key'     => $idempotencyKey !== '' ? $idempotencyKey : null,
                'created_at'          => $now,
            ]);

            $this->repo->adjustStagingBalance($stagingLocId, $sku, +1);
            $this->repo->setUnitStagingState($unitId, $stagingLocId, $now);

            return [
                'idempotent_replay'   => false,
                'movement_id'         => $movId,
                'staging_location_id' => $stagingLocId,
                'staged_at'           => $now,
            ];
        });
    }

    /**
     * Move a unit OUT of virtual staging (`STAGING_OUT_HANDOVER`, `STAGING_RETURN_CANCEL`, `STAGING_RETURN_SUB`, `STAGING_MANUAL_OUT`).
     */
    public function recordStagingOut(array $params): array
    {
        $unitId = (int) ($params['unit_id'] ?? 0);
        $movementType = strtoupper(trim((string) ($params['movement_type'] ?? self::MOVEMENT_OUT_HANDOVER)));
        $flowType = $this->normalizeFlowType((string) ($params['flow_type'] ?? 'EXPRESS'));
        $skuOverride = trim((string) ($params['sku'] ?? ''));
        $destSourceLocId = isset($params['source_location_id']) && (int) $params['source_location_id'] > 0
            ? (int) $params['source_location_id']
            : null;
        $orderNumber = isset($params['order_number']) ? trim((string) $params['order_number']) : null;
        $actorId = !empty($params['actor_id']) ? (int) $params['actor_id'] : null;
        $actorUsername = isset($params['actor_username']) ? trim((string) $params['actor_username']) : null;
        $note = isset($params['note']) ? trim((string) $params['note']) : null;
        $idempotencyKey = trim((string) ($params['idempotency_key'] ?? ''));
        $revBerelianBatchId = !empty($params['reversed_berelian_batch_id']) ? (int) $params['reversed_berelian_batch_id'] : null;

        if ($unitId <= 0) {
            throw new OmsValidationException('unit_id is required for staging exit.');
        }
        if (!in_array($movementType, self::VALID_MOVEMENT_TYPES, true) || $movementType === self::MOVEMENT_IN) {
            throw new OmsValidationException("Invalid staging exit movement_type: {$movementType}");
        }

        if ($idempotencyKey !== '') {
            $existing = $this->repo->findMovementByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                return ['idempotent_replay' => true, 'movement' => $existing];
            }
        }

        return OmsDb::transactional($this->db, function () use (
            $unitId,
            $movementType,
            $flowType,
            $skuOverride,
            $destSourceLocId,
            $orderNumber,
            $actorId,
            $actorUsername,
            $note,
            $idempotencyKey,
            $revBerelianBatchId
        ): array {
            if ($idempotencyKey !== '') {
                $existing = $this->repo->findMovementByIdempotencyKey($idempotencyKey);
                if ($existing !== null) {
                    return ['idempotent_replay' => true, 'movement' => $existing];
                }
            }

            $unit = $this->repo->lockUnit($unitId);
            if (!$unit || empty($unit['staging_location_id'])) {
                return ['idempotent_replay' => true, 'skipped_not_in_staging' => true];
            }

            $stagingLocId = (int) $unit['staging_location_id'];
            $sku = $skuOverride !== '' ? $skuOverride : (string) ($unit['shipped_sku'] ?: $unit['ordered_sku']);
            $effSourceId = $destSourceLocId ?: (!empty($unit['source_location_id']) ? (int) $unit['source_location_id'] : null);
            $effOrderNum = ($orderNumber !== null && $orderNumber !== '') ? $orderNumber : ($unit['order_number'] ?? null);
            $meta = $this->repo->getVariantMeta($sku);

            $movId = $this->repo->insertMovement([
                'staging_location_id' => $stagingLocId,
                'source_location_id'  => $effSourceId,
                'unit_id'             => $unitId,
                'order_number'        => $effOrderNum,
                'flow_type'           => $flowType,
                'sku'                 => $sku,
                'product_name'        => $meta['full_name'],
                'size'                => $meta['size'],
                'quantity'            => 1,
                'movement_type'       => $movementType,
                'actor_id'            => $actorId,
                'actor_username'      => $actorUsername,
                'note'                       => $note ?: self::defaultExitNote($movementType),
                'idempotency_key'            => $idempotencyKey !== '' ? $idempotencyKey : null,
                'reversed_berelian_batch_id' => $revBerelianBatchId,
                'created_at'                 => self::tehranNow(),
            ]);

            $this->repo->adjustStagingBalance($stagingLocId, $sku, -1);
            $this->repo->setUnitStagingState($unitId, null, null);

            return [
                'idempotent_replay'   => false,
                'movement_id'         => $movId,
                'staging_location_id' => $stagingLocId,
            ];
        });
    }

    public function getOverview(array $filters = []): array
    {
        $warehouses = $this->repo->getStagingWarehouses(false);
        $routing = $this->getRoutingConfig();
        $staleHours = (int) ($routing['stale_warning_hours'] ?? 24);
        $data = $this->repo->getOverviewStatsAndItems($filters, $staleHours);

        return [
            'staging_warehouses' => $warehouses,
            'staging_routing'    => $routing,
            'kpi'                => $data['kpi'],
            'items'              => $data['items'],
        ];
    }

    public function getMovements(array $filters = []): array
    {
        $page = isset($filters['page']) ? (int) $filters['page'] : 1;
        $limit = isset($filters['limit']) ? (int) $filters['limit'] : 50;
        return $this->repo->getMovementsPaginated($filters, $page, $limit);
    }

    public function normalizeFlowType(string $flowType): string
    {
        $upper = strtoupper(trim($flowType));
        if (in_array($upper, self::VALID_FLOW_TYPES, true)) {
            return $upper;
        }
        return 'EXPRESS';
    }

    private static function tehranNow(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Tehran')))->format('Y-m-d H:i:s');
    }

    private static function defaultExitNote(string $movementType): string
    {
        return match ($movementType) {
            self::MOVEMENT_OUT_HANDOVER  => 'خروج بابت تحویل به پیک / راننده انبار',
            self::MOVEMENT_RETURN_CANCEL => 'برگشت به انبار مبدا بابت کنسلی',
            self::MOVEMENT_RETURN_SUB    => 'برگشت به انبار مبدا بابت جایگزینی / تعویض',
            self::MOVEMENT_MANUAL_OUT    => 'خروج دستی از انبار کنارگذاری',
            default => $movementType,
        };
    }
}
