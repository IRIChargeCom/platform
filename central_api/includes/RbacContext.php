<?php
/**
 * Central RBAC, Warehouse-Scope, Field-Masking, and Real-Time Session Policy Context.
 *
 * Resolves the authenticated user & effective role strictly from the database
 * (`user_sessions` -> `users` -> `roles`), enforces IP / working-hours / optional
 * trusted-device policies on every request, and provides response sanitizers and
 * authorization guards so zero restricted fields or cross-warehouse data leak.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../services/oms/OmsExceptions.php';
require_once __DIR__ . '/../services/oms/OmsDb.php';

class RbacContext
{
    public const TRUSTED_DEVICE_COOKIE = 'pachin_trusted_device';
    public const HEARTBEAT_TTL_SECONDS = 900; // 15 minutes

    public const DEFAULT_FIELD_PERMISSIONS = [
        'show_prices' => true,
        'show_sales_source' => true,
        'show_customer_phone' => true,
        'allow_manual_warehouse_override' => true,
        'allow_free_substitution' => true,
        'allow_without_barcode' => true,
    ];

    public const MONETARY_KEYS = [
        'price',
        'purchase_price',
        'buy_price',
        'sell_price',
        'base_selling_price',
        'wholesale_price',
        'total',
        'total_amount',
        'unit_price',
        'commission',
        'fee_amount',
        'total_payable',
        'payable',
        'base_cost',
        'unit_cost',
        'm_kol',
        'amount',
        'signed_amount',
        'opening_balance',
        'closing_balance',
        'discount_amount',
        'shipping_cost',
        'net_payable',
        'gross_sales',
    ];

    public const PHONE_KEYS = [
        'customer_mobile',
        'customer_phone',
        'mobile',
        'phone',
        'biker_mobile',
        'buyer_phone',
    ];

    private const CLOUDFLARE_IPV4_CIDRS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    private const CLOUDFLARE_IPV6_CIDRS = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    private bool $isSystemContext;
    private bool $isSuperAdmin;
    private bool $isTrueSuperAdmin;
    private bool $isPreviewMode;
    private ?int $previewRoleId;
    private ?array $user;
    private ?array $actualRole;
    private ?array $effectiveRole;
    private array $permissions;
    private array $fieldPermissions;
    private ?array $allowedLocationCodes;
    private string $clientIp;
    private string $sessionToken;

    private function __construct(array $init)
    {
        $this->isSystemContext = (bool) ($init['is_system'] ?? false);
        $this->isSuperAdmin = (bool) ($init['is_super_admin'] ?? false);
        $this->isTrueSuperAdmin = (bool) ($init['is_true_super_admin'] ?? false);
        $this->isPreviewMode = (bool) ($init['is_preview_mode'] ?? false);
        $this->previewRoleId = $init['preview_role_id'] ?? null;
        $this->user = $init['user'] ?? null;
        $this->actualRole = $init['actual_role'] ?? null;
        $this->effectiveRole = $init['effective_role'] ?? null;
        $this->permissions = $init['permissions'] ?? [];
        $this->fieldPermissions = $init['field_permissions'] ?? self::DEFAULT_FIELD_PERMISSIONS;
        $this->allowedLocationCodes = $init['allowed_location_codes'] ?? null;
        $this->clientIp = (string) ($init['client_ip'] ?? '127.0.0.1');
        $this->sessionToken = (string) ($init['session_token'] ?? '');
    }

    public static function systemContext(): self
    {
        return new self([
            'is_system' => true,
            'is_super_admin' => true,
            'is_true_super_admin' => true,
            'is_preview_mode' => false,
            'permissions' => [],
            'field_permissions' => self::DEFAULT_FIELD_PERMISSIONS,
            'allowed_location_codes' => null,
            'client_ip' => self::extractRealClientIp(),
        ]);
    }

    /**
     * Resolve RBAC context from the current HTTP request or CLI environment.
     */
    public static function fromRequest(PDO $db, bool $requireSessionOnUiKey = false): self
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_X_USER_SESSION_TOKEN']) && empty($_SERVER['HTTP_X_FORCE_HTTP_RBAC'])) {
            return self::systemContext();
        }

        $headers = self::getNormalizedHeaders();
        $sessionToken = trim((string) ($headers['x-user-session-token'] ?? ''));
        $submittedApiKey = trim((string) ($headers['x-api-key'] ?? ($_GET['api_key'] ?? $_POST['api_key'] ?? '')));

        if ($sessionToken === '') {
            if (
                $submittedApiKey !== ''
                && (
                    (defined('WORDPRESS_PLUGIN_SECRET') && hash_equals((string) WORDPRESS_PLUGIN_SECRET, $submittedApiKey))
                    || (defined('LOCAL_AGENT_API_KEY') && hash_equals((string) LOCAL_AGENT_API_KEY, $submittedApiKey))
                )
            ) {
                return self::systemContext();
            }

            if ($requireSessionOnUiKey) {
                throw new OmsDomainException(
                    'توکن نشست کاربری ارسال نشده است. لطفاً مجدداً وارد شوید.',
                    401,
                    'SESSION_REQUIRED'
                );
            }

            return self::systemContext();
        }

        $authDb = self::resolveAuthDb($db);
        $previewRoleIdRaw = trim((string) ($headers['x-preview-role-id'] ?? ''));
        $previewRoleId = ($previewRoleIdRaw !== '' && ctype_digit($previewRoleIdRaw) && (int) $previewRoleIdRaw > 0)
            ? (int) $previewRoleIdRaw
            : null;

        $trustedDeviceToken = self::extractTrustedDeviceToken($headers);
        $clientIp = self::extractRealClientIp();

        return self::resolveFromSessionToken($authDb, $sessionToken, $clientIp, $trustedDeviceToken, $previewRoleId, true);
    }

    /**
     * Resolve and enforce session policy directly from a session token.
     */
    public static function resolveFromSessionToken(
        PDO $authDb,
        string $sessionToken,
        string $clientIp,
        ?string $trustedDeviceToken = null,
        ?int $previewRoleId = null,
        bool $updateLastUsed = true
    ): self {
        $stmt = $authDb->prepare("
            SELECT s.id AS session_id, s.token AS session_token, s.user_id,
                   u.username, u.full_name, u.is_local_only,
                   u.access_policy_override, u.require_trusted_device_override,
                   u.role_id,
                   r.id AS actual_role_id, r.name AS actual_role_name, r.slug AS actual_role_slug,
                   r.permissions AS actual_permissions, r.field_permissions AS actual_field_permissions,
                   r.allowed_categories AS actual_allowed_categories,
                   r.allowed_location_codes AS actual_allowed_location_codes,
                   r.access_policy AS actual_access_policy, r.allowed_store_code AS actual_allowed_store_code,
                   r.allowed_static_ips AS actual_allowed_static_ips,
                   r.require_trusted_device AS actual_require_trusted_device,
                   r.work_hours_enabled AS actual_work_hours_enabled,
                   r.work_hours_start AS actual_work_hours_start,
                   r.work_hours_end AS actual_work_hours_end
            FROM user_sessions s
            INNER JOIN users u ON u.id = s.user_id
            LEFT JOIN roles r ON r.id = u.role_id
            WHERE s.token = :tok
            LIMIT 1
        ");
        $stmt->execute([':tok' => $sessionToken]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new OmsDomainException(
                'نشست کاربری معتبر نیست یا منقضی شده است؛ لطفاً مجدداً وارد شوید.',
                401,
                'INVALID_SESSION'
            );
        }

        $actualRole = [
            'id' => $row['actual_role_id'] !== null ? (int) $row['actual_role_id'] : null,
            'name' => $row['actual_role_name'] ?? '',
            'slug' => $row['actual_role_slug'] ?? '',
            'permissions' => $row['actual_permissions'] ?? '[]',
            'field_permissions' => $row['actual_field_permissions'] ?? null,
            'allowed_categories' => $row['actual_allowed_categories'] ?? null,
            'allowed_location_codes' => $row['actual_allowed_location_codes'] ?? null,
            'access_policy' => $row['actual_access_policy'] ?? 'ONLINE',
            'allowed_store_code' => $row['actual_allowed_store_code'] ?? null,
            'allowed_static_ips' => $row['actual_allowed_static_ips'] ?? null,
            'require_trusted_device' => (int) ($row['actual_require_trusted_device'] ?? 0),
            'work_hours_enabled' => (int) ($row['actual_work_hours_enabled'] ?? 0),
            'work_hours_start' => $row['actual_work_hours_start'] ?? null,
            'work_hours_end' => $row['actual_work_hours_end'] ?? null,
        ];

        $userRow = [
            'id' => (int) $row['user_id'],
            'username' => (string) $row['username'],
            'full_name' => (string) ($row['full_name'] ?? ''),
            'is_local_only' => (int) ($row['is_local_only'] ?? 0),
            'access_policy_override' => $row['access_policy_override'] ?? 'INHERIT',
            'require_trusted_device_override' => $row['require_trusted_device_override'],
            'role_id' => $row['role_id'] !== null ? (int) $row['role_id'] : null,
            'role_slug' => $actualRole['slug'],
            'role_name' => $actualRole['name'],
        ];

        // Enforce real-time session policy on the ACTUAL logged-in user (never on previewed role!)
        self::enforceSessionPolicy(
            $authDb,
            $userRow,
            $actualRole,
            $clientIp,
            $trustedDeviceToken,
            $sessionToken
        );

        if ($updateLastUsed) {
            try {
                $authDb->prepare("UPDATE user_sessions SET last_used_at = NOW() WHERE id = :id")
                    ->execute([':id' => (int) $row['session_id']]);
            } catch (Throwable $ignore) {
            }
        }

        $isTrueSuperAdmin = ($actualRole['slug'] === 'admin');
        $effectiveRole = $actualRole;
        $isPreviewMode = false;
        $resolvedPreviewId = null;

        // Honor X-Preview-Role-Id ONLY when verified session belongs to a true Super Admin
        if ($isTrueSuperAdmin && $previewRoleId !== null && $previewRoleId !== (int) $actualRole['id']) {
            $prStmt = $authDb->prepare("SELECT * FROM roles WHERE id = :id LIMIT 1");
            $prStmt->execute([':id' => $previewRoleId]);
            $prRow = $prStmt->fetch(PDO::FETCH_ASSOC);
            if ($prRow) {
                $effectiveRole = $prRow;
                $isPreviewMode = true;
                $resolvedPreviewId = (int) $prRow['id'];
            }
        }

        $isEffectiveSuperAdmin = (($effectiveRole['slug'] ?? '') === 'admin');
        $perms = self::decodePermissions($effectiveRole['permissions'] ?? '[]');
        $fieldPerms = self::decodeFieldPermissions($effectiveRole['field_permissions'] ?? null);
        $allowedLocs = self::decodeAllowedLocationCodes($effectiveRole['allowed_location_codes'] ?? null);

        return new self([
            'is_system' => false,
            'is_super_admin' => $isEffectiveSuperAdmin,
            'is_true_super_admin' => $isTrueSuperAdmin,
            'is_preview_mode' => $isPreviewMode,
            'preview_role_id' => $resolvedPreviewId,
            'user' => $userRow,
            'actual_role' => $actualRole,
            'effective_role' => $effectiveRole,
            'permissions' => $perms,
            'field_permissions' => $fieldPerms,
            'allowed_location_codes' => $allowedLocs,
            'client_ip' => $clientIp,
            'session_token' => $sessionToken,
        ]);
    }

    /**
     * Enforce IP network policy, optional trusted device lock, and Tehran working hours.
     */
    public static function enforceSessionPolicy(
        PDO $authDb,
        array $userRow,
        array $roleRow,
        string $clientIp,
        ?string $trustedDeviceToken = null,
        ?string $sessionToken = null,
        ?DateTimeInterface $nowOverride = null
    ): void {
        $isAdmin = (($roleRow['slug'] ?? '') === 'admin');
        if ($isAdmin) {
            return;
        }

        // 1. Resolve effective access policy
        $overridePolicy = strtoupper(trim((string) ($userRow['access_policy_override'] ?? 'INHERIT')));
        $rolePolicy = strtoupper(trim((string) ($roleRow['access_policy'] ?? 'ONLINE')));
        if ($overridePolicy !== '' && $overridePolicy !== 'INHERIT') {
            $effectivePolicy = $overridePolicy;
        } elseif (!empty($userRow['is_local_only'])) {
            $effectivePolicy = 'SHOP_NETWORK_ONLY';
        } else {
            $effectivePolicy = $rolePolicy ?: 'ONLINE';
        }

        // 2. Resolve optional Trusted Device requirement
        $reqTrustedOverride = $userRow['require_trusted_device_override'] ?? null;
        if ($reqTrustedOverride !== null && $reqTrustedOverride !== '') {
            $requireTrustedDevice = ((int) $reqTrustedOverride === 1);
        } else {
            $requireTrustedDevice = !empty($roleRow['require_trusted_device']) || ($effectivePolicy === 'TRUSTED_DEVICE');
        }

        // 3. Enforce SHOP_NETWORK_ONLY
        if ($effectivePolicy === 'SHOP_NETWORK_ONLY') {
            $ipAllowed = self::isIpAllowedForShopNetwork(
                $authDb,
                $clientIp,
                $roleRow['allowed_store_code'] ?? null,
                $roleRow['allowed_static_ips'] ?? null
            );
            if (!$ipAllowed) {
                self::revokeSessionToken($authDb, $sessionToken);
                throw new OmsDomainException(
                    'دسترسی این حساب فقط در شبکه داخلی فروشگاه مجاز است؛ اتصال شما قطع شد.',
                    403,
                    'ACCESS_POLICY_VIOLATION',
                    ['client_ip' => $clientIp, 'policy' => 'SHOP_NETWORK_ONLY']
                );
            }
        }

        // 4. Enforce Optional Trusted Device Lock
        if ($requireTrustedDevice) {
            $deviceOk = self::verifyTrustedDeviceToken(
                $authDb,
                $trustedDeviceToken,
                isset($userRow['id']) ? (int) $userRow['id'] : null,
                isset($roleRow['id']) ? (int) $roleRow['id'] : null
            );
            if (!$deviceOk) {
                self::revokeSessionToken($authDb, $sessionToken);
                throw new OmsDomainException(
                    'دسترسی این حساب فقط از روی دستگاه تاییدشده (Trusted Device) مجاز است؛ مجوز دستگاه نامعتبر یا لغو شده است.',
                    403,
                    'TRUSTED_DEVICE_REQUIRED',
                    ['policy' => 'TRUSTED_DEVICE']
                );
            }
        }

        // 5. Enforce Working Hours in Asia/Tehran
        if (!empty($roleRow['work_hours_enabled'])) {
            $start = trim((string) ($roleRow['work_hours_start'] ?? ''));
            $end = trim((string) ($roleRow['work_hours_end'] ?? ''));
            if ($start !== '' && $end !== '') {
                $tz = new DateTimeZone('Asia/Tehran');
                $now = $nowOverride
                    ? (new DateTimeImmutable($nowOverride->format('Y-m-d H:i:s'), $tz))
                    : new DateTimeImmutable('now', $tz);
                if (!self::isTimeWithinWindow($now->format('H:i:s'), $start, $end)) {
                    self::revokeSessionToken($authDb, $sessionToken);
                    $startShort = substr($start, 0, 5);
                    $endShort = substr($end, 0, 5);
                    throw new OmsDomainException(
                        "دسترسی این گروه کاربری فقط در ساعات کاری مجاز ({$startShort} تا {$endShort} به وقت تهران) امکان‌پذیر است.",
                        403,
                        'OUTSIDE_WORK_HOURS',
                        ['start' => $startShort, 'end' => $endShort, 'now' => $now->format('H:i')]
                    );
                }
            }
        }
    }

    public static function isTimeWithinWindow(string $currentHms, string $startHms, string $endHms): bool
    {
        $toSec = static function (string $t): int {
            $parts = explode(':', trim($t));
            $h = (int) ($parts[0] ?? 0);
            $m = (int) ($parts[1] ?? 0);
            $s = (int) ($parts[2] ?? 0);
            return ($h * 3600) + ($m * 60) + $s;
        };
        $nowSec = $toSec($currentHms);
        $startSec = $toSec($startHms);
        $endSec = $toSec($endHms);

        if ($startSec <= $endSec) {
            return $nowSec >= $startSec && $nowSec <= $endSec;
        }
        // Overnight shift (e.g., 22:00 to 06:00)
        return $nowSec >= $startSec || $nowSec <= $endSec;
    }

    public static function isIpAllowedForShopNetwork(
        PDO $authDb,
        string $clientIp,
        ?string $allowedStoreCode,
        ?string $allowedStaticIps
    ): bool {
        if ($clientIp === '') {
            return false;
        }
        // 1. Private LAN / Loopback IP (RFC1918 + ::1)
        if (self::isPrivateOrLoopbackIp($clientIp)) {
            return true;
        }
        // 2. Configured static IPs / CIDRs
        if ($allowedStaticIps !== null && trim($allowedStaticIps) !== '' && self::ipMatchesCidrOrList($clientIp, $allowedStaticIps)) {
            return true;
        }
        // 3. Fresh dynamic store heartbeat (within 15 minutes)
        $storeCode = strtoupper(trim((string) $allowedStoreCode));
        if ($storeCode !== '') {
            try {
                $stmt = $authDb->prepare("
                    SELECT public_ip
                    FROM store_network_heartbeats
                    WHERE store_code = :sc
                      AND TIMESTAMPDIFF(SECOND, updated_at, NOW()) <= :ttl
                    LIMIT 1
                ");
                $stmt->execute([
                    ':sc' => $storeCode,
                    ':ttl' => self::HEARTBEAT_TTL_SECONDS,
                ]);
                $hbIp = trim((string) $stmt->fetchColumn());
                if ($hbIp !== '' && strcasecmp($hbIp, $clientIp) === 0) {
                    return true;
                }
            } catch (Throwable $e) {
                error_log('Heartbeat IP check failed: ' . $e->getMessage());
            }
        }
        return false;
    }

    public static function verifyTrustedDeviceToken(
        PDO $authDb,
        ?string $rawToken,
        ?int $userId,
        ?int $roleId
    ): bool {
        $raw = trim((string) $rawToken);
        if ($raw === '') {
            return false;
        }
        $hash = hash('sha256', $raw);
        try {
            $stmt = $authDb->prepare("
                SELECT id, user_id, role_id
                FROM trusted_devices
                WHERE token_hash = :th
                  AND revoked_at IS NULL
                LIMIT 1
            ");
            $stmt->execute([':th' => $hash]);
            $dev = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$dev) {
                return false;
            }
            $devUid = $dev['user_id'] !== null ? (int) $dev['user_id'] : null;
            $devRid = $dev['role_id'] !== null ? (int) $dev['role_id'] : null;

            $matchesUser = ($devUid !== null && $userId !== null && $devUid === $userId);
            $matchesRole = ($devRid !== null && $roleId !== null && $devRid === $roleId);
            $matchesGlobal = ($devUid === null && $devRid === null);

            if (!$matchesUser && !$matchesRole && !$matchesGlobal) {
                return false;
            }

            $authDb->prepare("UPDATE trusted_devices SET last_used_at = NOW() WHERE id = :id")
                ->execute([':id' => (int) $dev['id']]);
            return true;
        } catch (Throwable $e) {
            error_log('Trusted device verify failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function revokeSessionToken(PDO $authDb, ?string $sessionToken): void
    {
        if ($sessionToken === null || $sessionToken === '') {
            return;
        }
        try {
            $authDb->prepare("DELETE FROM user_sessions WHERE token = :tok")
                ->execute([':tok' => $sessionToken]);
        } catch (Throwable $ignore) {
        }
    }

    /**
     * Extract real client IP server-side without trusting arbitrary client JSON fields.
     */
    public static function extractRealClientIp(): string
    {
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteAddr === '') {
            return '127.0.0.1';
        }

        if (self::isTrustedProxyIp($remoteAddr)) {
            $isLoopback = ($remoteAddr === '127.0.0.1' || $remoteAddr === '::1');
            $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
                return $cfIp;
            }
            if ($isLoopback) {
                $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
                if ($xff !== '') {
                    foreach (explode(',', $xff) as $candidate) {
                        $cand = trim($candidate);
                        if (filter_var($cand, FILTER_VALIDATE_IP)) {
                            return $cand;
                        }
                    }
                }
            }
        }

        return filter_var($remoteAddr, FILTER_VALIDATE_IP) ? $remoteAddr : '0.0.0.0';
    }

    public static function isTrustedProxyIp(string $ip): bool
    {
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        $extra = defined('TRUSTED_PROXY_CIDRS') && is_array(TRUSTED_PROXY_CIDRS) ? TRUSTED_PROXY_CIDRS : [];
        $cidrs = array_merge(self::CLOUDFLARE_IPV4_CIDRS, self::CLOUDFLARE_IPV6_CIDRS, $extra);
        foreach ($cidrs as $cidr) {
            if (self::ipInCidr($ip, (string) $cidr)) {
                return true;
            }
        }
        return false;
    }

    public static function isPrivateOrLoopbackIp(string $ip): bool
    {
        if ($ip === '127.0.0.1' || $ip === '::1' || strtolower($ip) === 'localhost') {
            return true;
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $isPublic = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        return ($isPublic === false);
    }

    public static function ipMatchesCidrOrList(string $ip, string $rawList): bool
    {
        $trimmed = trim($rawList);
        if ($trimmed === '') {
            return false;
        }
        $items = [];
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = $decoded;
            }
        }
        if (empty($items)) {
            $items = preg_split('/[\s,;]+/', $trimmed) ?: [];
        }
        foreach ($items as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (strpos($entry, '/') !== false) {
                if (self::ipInCidr($ip, $entry)) {
                    return true;
                }
            } elseif (strcasecmp($ip, $entry) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function ipInCidr(string $ip, string $cidr): bool
    {
        if (strpos($cidr, '/') === false) {
            return strcasecmp($ip, $cidr) === 0;
        }
        [$subnet, $prefixLenRaw] = explode('/', $cidr, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $prefixLen = (int) $prefixLenRaw;
        if ($prefixLen < 0 || $prefixLen > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($prefixLen, 8);
        $remBits = $prefixLen % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subBin[$fullBytes]) & $mask)) {
                return false;
            }
        }
        return true;
    }

    public static function resolveAuthDb(PDO $db): PDO
    {
        try {
            $currentDb = (string) $db->query('SELECT DATABASE()')->fetchColumn();
            if ($currentDb === OmsDb::SANDBOX_DB_NAME) {
                $mainDb = (new Database())->getConnection();
                $mainDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                return $mainDb;
            }
        } catch (Throwable $ignore) {
        }
        return $db;
    }

    private static function getNormalizedHeaders(): array
    {
        $out = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($k, 5)));
                $out[$name] = $v;
            }
        }
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                $out[strtolower((string) $k)] = $v;
            }
        }
        return $out;
    }

    private static function extractTrustedDeviceToken(array $headers): ?string
    {
        if (!empty($_COOKIE[self::TRUSTED_DEVICE_COOKIE])) {
            return trim((string) $_COOKIE[self::TRUSTED_DEVICE_COOKIE]);
        }
        if (!empty($headers['x-trusted-device-token'])) {
            return trim((string) $headers['x-trusted-device-token']);
        }
        return null;
    }

    public static function decodePermissions($raw): array
    {
        if (is_array($raw)) {
            return array_values(array_unique(array_filter($raw, 'is_string')));
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return array_values(array_unique(array_filter($decoded, 'is_string')));
            }
        }
        return [];
    }

    public static function decodeFieldPermissions($raw): array
    {
        $res = self::DEFAULT_FIELD_PERMISSIONS;
        $arr = is_array($raw) ? $raw : (is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null);
        if (is_array($arr)) {
            foreach (self::DEFAULT_FIELD_PERMISSIONS as $k => $def) {
                if (array_key_exists($k, $arr)) {
                    $res[$k] = (bool) $arr[$k];
                }
            }
        }
        return $res;
    }

    public static function decodeAllowedLocationCodes($raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $arr = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($arr) || count($arr) === 0) {
            return null;
        }
        $codes = [];
        foreach ($arr as $c) {
            $up = strtoupper(trim((string) $c));
            if ($up !== '') {
                $codes[] = $up;
            }
        }
        $codes = array_values(array_unique($codes));
        return count($codes) > 0 ? $codes : null;
    }

    // -------------------------------------------------------------------------
    // Authorization & Scope Accessors
    // -------------------------------------------------------------------------

    public function isSystemContext(): bool { return $this->isSystemContext; }
    public function isSuperAdmin(): bool { return $this->isSuperAdmin; }
    public function isTrueSuperAdmin(): bool { return $this->isTrueSuperAdmin; }
    public function isPreviewMode(): bool { return $this->isPreviewMode; }
    public function getPreviewRoleId(): ?int { return $this->previewRoleId; }
    public function getUser(): ?array { return $this->user; }
    public function getUserId(): ?int { return isset($this->user['id']) ? (int) $this->user['id'] : null; }
    public function getUsername(): ?string { return $this->user['username'] ?? null; }
    public function getEffectiveRole(): ?array { return $this->effectiveRole; }
    public function getPermissions(): array { return $this->permissions; }
    public function getFieldPermissions(): array { return $this->fieldPermissions; }
    public function getClientIp(): string { return $this->clientIp; }

    public function getFieldPermission(string $key): bool
    {
        if ($this->isSystemContext || $this->isSuperAdmin) {
            return true;
        }
        return (bool) ($this->fieldPermissions[$key] ?? (self::DEFAULT_FIELD_PERMISSIONS[$key] ?? true));
    }

    public function getAllowedLocationCodes(): ?array
    {
        if ($this->isSystemContext || $this->isSuperAdmin) {
            return null;
        }
        return $this->allowedLocationCodes;
    }

    public function isLocationCodeAllowed(?string $code): bool
    {
        $allowed = $this->getAllowedLocationCodes();
        if ($allowed === null) {
            return true;
        }
        $norm = strtoupper(trim((string) $code));
        return $norm !== '' && in_array($norm, $allowed, true);
    }

    public function hasPermission(string $perm, array $fallbacks = []): bool
    {
        if ($this->isSystemContext || $this->isSuperAdmin) {
            return true;
        }
        $aliases = [
            'crm' => ['crm', 'crm_manage'],
            'crm_manage' => ['crm_manage', 'crm'],
            'users_roles' => ['users_roles', 'users_manage', 'roles_manage'],
            'users_manage' => ['users_manage', 'users_roles'],
            'roles_manage' => ['roles_manage', 'users_roles'],
            'warehouse_management' => ['warehouse_management', 'warehouse_manage'],
            'warehouse_manage' => ['warehouse_manage', 'warehouse_management'],
        ];
        $candidates = array_merge($aliases[$perm] ?? [$perm], $fallbacks);
        foreach ($candidates as $cand) {
            if (in_array($cand, $this->permissions, true)) {
                return true;
            }
            if (isset($aliases[$cand])) {
                foreach ($aliases[$cand] as $al) {
                    if (in_array($al, $this->permissions, true)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    public function requirePermission(string $perm, array $fallbacks = [], string $message = 'شما مجوز دسترسی به این بخش را ندارید.'): void
    {
        if (!$this->hasPermission($perm, $fallbacks)) {
            throw new OmsDomainException($message, 403, 'FORBIDDEN', ['required_permission' => $perm]);
        }
    }

    public function requireLocationAccess(PDO $db, ?int $locationId, ?string $locationCode = null): void
    {
        $allowed = $this->getAllowedLocationCodes();
        if ($allowed === null) {
            return;
        }
        $code = $locationCode;
        if (($code === null || $code === '') && $locationId !== null && $locationId > 0) {
            $stmt = $db->prepare("SELECT code FROM oms_locations WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $locationId]);
            $code = (string) $stmt->fetchColumn();
        }
        if ($code === '' || !in_array(strtoupper(trim($code)), $allowed, true)) {
            throw new OmsDomainException(
                'شما مجوز عملیات روی این انبار را ندارید.',
                403,
                'WAREHOUSE_SCOPE_FORBIDDEN',
                ['location_code' => $code, 'allowed_locations' => $allowed]
            );
        }
    }

    public function requireUnitLocationAccess(PDO $db, int $unitId): void
    {
        $allowed = $this->getAllowedLocationCodes();
        if ($allowed === null || $unitId <= 0) {
            return;
        }
        $stmt = $db->prepare("
            SELECT COALESCE(l_src.code, l_res.code) AS loc_code
            FROM oms_units u
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_reservations r ON r.id = u.reservation_id
            LEFT JOIN oms_locations l_res ON l_res.id = r.location_id
            WHERE u.id = :uid
            LIMIT 1
        ");
        $stmt->execute([':uid' => $unitId]);
        $locCode = (string) $stmt->fetchColumn();
        if ($locCode === '' || !in_array(strtoupper(trim($locCode)), $allowed, true)) {
            throw new OmsDomainException(
                'این سفارش متعلق به انبارهای مجاز گروه کاربری شما نیست.',
                403,
                'WAREHOUSE_SCOPE_FORBIDDEN',
                ['unit_id' => $unitId, 'unit_location' => $locCode, 'allowed_locations' => $allowed]
            );
        }
    }

    public function resolveDefaultAllowedLocationId(PDO $db): ?int
    {
        $allowed = $this->getAllowedLocationCodes();
        if ($allowed === null || empty($allowed)) {
            return null;
        }
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        $stmt = $db->prepare("
            SELECT id FROM oms_locations
            WHERE UPPER(code) IN ({$ph})
            ORDER BY COALESCE(allocation_priority, 999) ASC, id ASC
            LIMIT 1
        ");
        $stmt->execute($allowed);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }

    // -------------------------------------------------------------------------
    // Server-Side Filtering & Data Masking (Zero DevTools Leakage)
    // -------------------------------------------------------------------------

    public function sanitizeOmsResponse(array $payload, ?PDO $db = null): array
    {
        if ($this->isSystemContext || $this->isSuperAdmin) {
            return $payload;
        }

        $allowedLocs = $this->getAllowedLocationCodes();
        $showPrices = $this->getFieldPermission('show_prices');
        $showSource = $this->getFieldPermission('show_sales_source');
        $showPhone = $this->getFieldPermission('show_customer_phone');

        if ($allowedLocs !== null) {
            $payload = $this->filterPayloadByAllowedLocations($payload, $allowedLocs, $db);
        }

        if (!$showSource) {
            $payload = $this->maskSalesSourceInPayload($payload);
        }

        if (!$showPrices || !$showPhone) {
            $payload = $this->stripSensitiveKeysRecursively($payload, !$showPrices, !$showPhone);
        }

        return $payload;
    }

    public function sanitizeLegacyVariantsOrProducts(array $rows): array
    {
        if ($this->isSystemContext || $this->isSuperAdmin) {
            return $rows;
        }
        $allowedLocs = $this->getAllowedLocationCodes();
        $showPrices = $this->getFieldPermission('show_prices');

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                $out[] = $row;
                continue;
            }
            if ($allowedLocs !== null) {
                $row = $this->filterWarehouseFieldsOnItem($row, $allowedLocs);
            }
            if (!$showPrices) {
                $row = $this->stripSensitiveKeysRecursively($row, true, false);
            }
            $out[] = $row;
        }
        return $out;
    }

    private function filterPayloadByAllowedLocations(array $payload, array $allowedLocs, ?PDO $db = null): array
    {
        $whListKeys = ['warehouses', 'all_physical_warehouses', 'sellable_active', 'locations'];
        foreach ($whListKeys as $wk) {
            if (isset($payload[$wk]) && is_array($payload[$wk])) {
                $payload[$wk] = array_values(array_filter($payload[$wk], static function ($loc) use ($allowedLocs): bool {
                    if (!is_array($loc)) {
                        return false;
                    }
                    $code = strtoupper(trim((string) ($loc['code'] ?? ($loc['location_code'] ?? ''))));
                    return $code !== '' && in_array($code, $allowedLocs, true);
                }));
            }
        }

        $queueKeys = [
            'pending', 'awaiting_handover', 'history',
            'pending_orders', 'awaiting_handover_orders', 'history_orders',
            'queue', 'orders', 'staged_items', 'urgent_recall_items', 'active_shipments',
        ];
        foreach ($queueKeys as $qk) {
            if (isset($payload[$qk]) && is_array($payload[$qk])) {
                $payload[$qk] = $this->filterUnitCollectionByAllowedLocations($payload[$qk], $allowedLocs);
            }
        }

        // Handle items[] (SKU search, returns, workbench, or generic rows)
        if (isset($payload['items']) && is_array($payload['items'])) {
            $filteredItems = [];
            foreach ($payload['items'] as $item) {
                if (!is_array($item)) {
                    $filteredItems[] = $item;
                    continue;
                }
                if (isset($item['unit_id']) || isset($item['source_location_code']) || isset($item['reserved_loc_code'])) {
                    if (!$this->itemMatchesAllowedLocations($item, $allowedLocs)) {
                        continue;
                    }
                }
                $filteredItems[] = $this->filterWarehouseFieldsOnItem($item, $allowedLocs);
            }
            $payload['items'] = array_values($filteredItems);
        }

        // Single variant/order/unit objects inside payload
        foreach (['variant', 'ordered_variant', 'scanned_variant', 'unit', 'order'] as $singleKey) {
            if (isset($payload[$singleKey]) && is_array($payload[$singleKey])) {
                $payload[$singleKey] = $this->filterWarehouseFieldsOnItem($payload[$singleKey], $allowedLocs);
            }
        }
        $payload = $this->filterWarehouseFieldsOnItem($payload, $allowedLocs);

        // Recompute hub_summary counts strictly scoped to allowed locations & station permissions
        if (isset($payload['counts']) && is_array($payload['counts']) && $db !== null) {
            $payload['counts'] = $this->recomputeScopedHubCounts($db, $payload['counts'], $allowedLocs);
        }

        return $payload;
    }

    private function filterUnitCollectionByAllowedLocations(array $list, array $allowedLocs): array
    {
        $filtered = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (isset($entry['units']) && is_array($entry['units'])) {
                $keptUnits = [];
                foreach ($entry['units'] as $u) {
                    if (is_array($u) && $this->itemMatchesAllowedLocations($u, $allowedLocs)) {
                        $keptUnits[] = $this->filterWarehouseFieldsOnItem($u, $allowedLocs);
                    }
                }
                if (count($keptUnits) === 0) {
                    continue;
                }
                $entry['units'] = $keptUnits;
                $entry['unit_ids'] = array_map(static fn(array $u): int => (int) ($u['unit_id'] ?? $u['id'] ?? 0), $keptUnits);
                $entry['total_units'] = count($keptUnits);
            } elseif (!$this->itemMatchesAllowedLocations($entry, $allowedLocs)) {
                continue;
            }

            $filtered[] = $this->filterWarehouseFieldsOnItem($entry, $allowedLocs);
        }
        return array_values($filtered);
    }

    private function itemMatchesAllowedLocations(array $item, array $allowedLocs): bool
    {
        $candidates = [
            $item['source_location_code'] ?? null,
            $item['reserved_loc_code'] ?? null,
            $item['display_source_code'] ?? null,
            $item['location_code'] ?? null,
        ];
        foreach ($candidates as $cand) {
            $up = strtoupper(trim((string) $cand));
            if ($up !== '' && in_array($up, $allowedLocs, true)) {
                return true;
            }
        }
        return false;
    }

    private function filterWarehouseFieldsOnItem(array $item, array $allowedLocs): array
    {
        foreach (['warehouse_stocks', 'stocks_by_location'] as $wsKey) {
            if (isset($item[$wsKey]) && is_array($item[$wsKey])) {
                $kept = [];
                $scopedSum = 0;
                foreach ($item[$wsKey] as $k => $ws) {
                    if (is_array($ws)) {
                        $code = strtoupper(trim((string) ($ws['code'] ?? ($ws['location_code'] ?? $k))));
                        if ($code !== '' && in_array($code, $allowedLocs, true)) {
                            if (is_string($k)) {
                                $kept[$k] = $ws;
                            } else {
                                $kept[] = $ws;
                            }
                            $scopedSum += (int) ($ws['on_hand'] ?? $ws['qty'] ?? $ws['quantity'] ?? 0);
                        }
                    }
                }
                $item[$wsKey] = $kept;
                if (array_key_exists('current_stock', $item)) {
                    $item['current_stock'] = $scopedSum;
                }
            }
        }
        if (isset($item['inventory']) && is_string($item['inventory'])) {
            $decodedInv = json_decode($item['inventory'], true);
            if (is_array($decodedInv)) {
                $keptInv = array_values(array_filter($decodedInv, static function ($inv) use ($allowedLocs): bool {
                    $code = strtoupper(trim((string) ($inv['warehouse_code'] ?? ($inv['code'] ?? ''))));
                    if ($code === '' && isset($inv['warehouse_id'])) {
                        $whMap = [1 => 'W1', 2 => 'W2', 3 => 'W3'];
                        $code = $whMap[(int) $inv['warehouse_id']] ?? '';
                    }
                    return $code !== '' && in_array($code, $allowedLocs, true);
                }));
                $item['inventory'] = json_encode($keptInv, JSON_UNESCAPED_UNICODE);
            }
        }
        if (isset($item['units']) && is_array($item['units'])) {
            foreach ($item['units'] as $idx => $subUnit) {
                if (is_array($subUnit)) {
                    $item['units'][$idx] = $this->filterWarehouseFieldsOnItem($subUnit, $allowedLocs);
                }
            }
        }
        return $item;
    }

    private function recomputeScopedHubCounts(PDO $db, array $origCounts, array $allowedLocs): array
    {
        $ph = implode(',', array_fill(0, count($allowedLocs), '?'));
        $sql = "
            SELECT
                SUM(CASE WHEN u.state = 'RESERVED' AND oi.shipping_type = 'NORMAL' THEN 1 ELSE 0 END) AS normal_pending,
                SUM(CASE WHEN u.state = 'PICKED_AND_PACKED' AND oi.shipping_type = 'NORMAL' AND u.normal_staged_at IS NOT NULL AND u.label_status = 'NONE' THEN 1 ELSE 0 END) AS normal_staged_waiting_barcode,
                SUM(CASE WHEN u.state = 'RESERVED' AND (oi.shipping_type IS NULL OR oi.shipping_type IN ('EXPRESS','SBS','HEAVY','NEXT_DAY')) THEN 1 ELSE 0 END) AS express_pending,
                SUM(CASE WHEN u.state = 'RESERVED' AND oi.shipping_type = 'FBM' THEN 1 ELSE 0 END) AS fbm_pending,
                SUM(CASE WHEN u.state = 'PICKED_AND_PACKED' AND oi.shipping_type = 'NORMAL' AND u.label_status = 'ACTIVE' THEN 1 ELSE 0 END) AS ready_handover_normal,
                SUM(CASE WHEN u.state IN ('PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION') AND (oi.shipping_type IS NULL OR oi.shipping_type <> 'NORMAL') THEN 1 ELSE 0 END) AS ready_handover_express,
                SUM(CASE WHEN u.state IN ('RETURN_REQUESTED','RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED') THEN 1 ELSE 0 END) AS return_expected
            FROM oms_units u
            LEFT JOIN oms_snapp_order_items oi ON oi.id = u.order_item_id
            LEFT JOIN oms_locations l_src ON l_src.id = u.source_location_id
            LEFT JOIN oms_reservations r ON r.id = u.reservation_id
            LEFT JOIN oms_locations l_res ON l_res.id = r.location_id
            WHERE u.state IN ('RESERVED','PICKED_AND_PACKED','HANDOVER_PENDING_VERIFICATION','RETURN_REQUESTED','RETURN_IN_TRANSIT','RETURNED_TO_SNAPP','SNAPP_UNEXPLAINED')
              AND UPPER(COALESCE(l_src.code, l_res.code, '')) IN ({$ph})
        ";
        $stmt = $db->prepare($sql);
        $stmt->execute($allowedLocs);
        $c = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $canSt1 = $this->hasPermission('oms_station_1');
        $canSt2 = $this->hasPermission('oms_station_2', ['oms_station_2_express_pop', 'oms_station_2_manual_order']);
        $canSt3 = $this->hasPermission('oms_station_3');
        $canSt4 = $this->hasPermission('oms_station_4');

        $normPend = $canSt1 ? (int) ($c['normal_pending'] ?? 0) : 0;
        $expPend = $canSt2 ? (int) ($c['express_pending'] ?? 0) : 0;
        $fbmPend = $canSt2 ? (int) ($c['fbm_pending'] ?? 0) : 0;
        $readyNorm = $canSt1 ? (int) ($c['ready_handover_normal'] ?? 0) : 0;
        $readyExp = $canSt2 ? (int) ($c['ready_handover_express'] ?? 0) : 0;

        return [
            'normal_pending' => $normPend,
            'normal_staged_waiting_barcode' => $canSt1 ? (int) ($c['normal_staged_waiting_barcode'] ?? 0) : 0,
            'express_pending' => $expPend,
            'fbm_pending' => $fbmPend,
            'pack_pending_total' => $normPend + $expPend + $fbmPend,
            'ready_handover_normal' => $readyNorm,
            'ready_handover_express' => $readyExp,
            'ready_handover_total' => $readyNorm + $readyExp,
            'return_expected' => $canSt3 ? (int) ($c['return_expected'] ?? 0) : 0,
            'urgent_recall_count' => $canSt4 ? (int) ($origCounts['urgent_recall_count'] ?? 0) : 0,
            'dlq_count' => ($canSt1 || $canSt4) ? (int) ($origCounts['dlq_count'] ?? 0) : 0,
            'fbs_open_discrepancies_count' => $canSt4 ? (int) ($origCounts['fbs_open_discrepancies_count'] ?? 0) : 0,
            'fbs_ready_for_claim_count' => $canSt4 ? (int) ($origCounts['fbs_ready_for_claim_count'] ?? 0) : 0,
            'fbs_reconcile_mode' => $origCounts['fbs_reconcile_mode'] ?? 'SHADOW_REPORT_ONLY',
        ];
    }

    private function maskSalesSourceInPayload(array $payload): array
    {
        if (isset($payload['vendors']) && is_array($payload['vendors'])) {
            $payload['vendors'] = [[
                'id' => 0,
                'vendor_code' => 'ONLINE',
                'label' => 'سفارش آنلاین',
                'is_primary' => 1,
            ]];
        }
        foreach (['sales_channels', 'channels'] as $ck) {
            if (isset($payload[$ck]) && is_array($payload[$ck])) {
                $payload[$ck] = [[
                    'id' => 0,
                    'code' => 'ONLINE',
                    'name' => 'سفارش آنلاین',
                    'channel_type' => 'IN_STORE',
                    'default_print_receipt' => 1,
                    'is_active' => 1,
                ]];
            }
        }
        return $this->maskSalesSourceRecursively($payload);
    }

    private function maskSalesSourceRecursively($node)
    {
        if (!is_array($node)) {
            return $node;
        }

        $unitOrOrderRef = $node['manual_order_id'] ?? $node['unit_id'] ?? $node['id'] ?? null;
        $hasOrderContext = array_key_exists('order_number', $node) || array_key_exists('channel', $node) || array_key_exists('channel_code', $node);

        if ($hasOrderContext) {
            $refCode = $unitOrOrderRef !== null && $unitOrOrderRef !== ''
                ? 'ORD-' . $unitOrOrderRef
                : ('ORD-' . abs(crc32((string) ($node['order_number'] ?? '0'))));

            if (array_key_exists('order_number', $node)) {
                $node['order_number'] = $refCode;
            }
            if (array_key_exists('order_key', $node)) {
                $node['order_key'] = $refCode;
            }
            if (array_key_exists('external_order_number', $node)) {
                unset($node['external_order_number']);
            }
            if (array_key_exists('label_serial', $node) && $node['label_serial'] !== null) {
                $node['label_serial'] = 'LBL-' . ($node['unit_id'] ?? $unitOrOrderRef ?? '1');
            }
        }

        foreach (['channel', 'channel_code', 'vendor_code', 'shipping_type'] as $k) {
            if (array_key_exists($k, $node)) {
                $node[$k] = 'ONLINE';
            }
        }
        foreach (['channel_label', 'channel_name', 'vendor_label', 'panel_label', 'source_channel_label'] as $k) {
            if (array_key_exists($k, $node)) {
                $node[$k] = 'سفارش آنلاین';
            }
        }
        foreach (['vendor_product_info_id', 'snapp_inventory_product_id'] as $k) {
            if (array_key_exists($k, $node)) {
                unset($node[$k]);
            }
        }
        foreach (['header_note', 'substitution_note', 'description', 'note'] as $tk) {
            if (isset($node[$tk]) && is_string($node[$tk])) {
                $node[$tk] = preg_replace(
                    '/(snappshop|snapp|woocommerce|woo|basalam|pasazh|dog2mo|grppvw|اسنپ‌شاپ|اسنپ|ووکامرس|باسلام|پاساژ|ویانزا|نصر)/iu',
                    'سفارش آنلاین',
                    $node[$tk]
                );
            }
        }

        foreach ($node as $k => $v) {
            if (is_array($v)) {
                $node[$k] = $this->maskSalesSourceRecursively($v);
            }
        }
        return $node;
    }

    private function stripSensitiveKeysRecursively($node, bool $stripPrices, bool $stripPhones)
    {
        if (!is_array($node)) {
            return $node;
        }
        $priceSet = $stripPrices ? array_flip(self::MONETARY_KEYS) : [];
        $phoneSet = $stripPhones ? array_flip(self::PHONE_KEYS) : [];

        foreach ($node as $k => $v) {
            $lk = is_string($k) ? strtolower($k) : '';
            if ($lk !== '' && (isset($priceSet[$lk]) || isset($phoneSet[$lk]))) {
                unset($node[$k]);
                continue;
            }
            if (is_array($v)) {
                $node[$k] = $this->stripSensitiveKeysRecursively($v, $stripPrices, $stripPhones);
            }
        }
        return $node;
    }

    public function toFrontendArray(): array
    {
        return [
            'is_system' => $this->isSystemContext,
            'is_super_admin' => $this->isSuperAdmin,
            'is_true_super_admin' => $this->isTrueSuperAdmin,
            'is_preview_mode' => $this->isPreviewMode,
            'preview_role_id' => $this->previewRoleId,
            'user' => $this->user,
            'effective_role' => $this->effectiveRole ? [
                'id' => (int) ($this->effectiveRole['id'] ?? 0),
                'name' => (string) ($this->effectiveRole['name'] ?? ''),
                'slug' => (string) ($this->effectiveRole['slug'] ?? ''),
            ] : null,
            'permissions' => $this->permissions,
            'field_permissions' => $this->fieldPermissions,
            'allowed_location_codes' => $this->allowedLocationCodes,
        ];
    }
}
