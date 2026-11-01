<?php
declare(strict_types=1);

/**
 * Reconcile missing WooCommerce variation IDs against the WooCommerce REST API.
 *
 * This script is intentionally CLI-only. Dry-run is the default; database writes
 * happen only when --apply is explicitly supplied.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This maintenance tool is CLI-only.\n");
}

ini_set('display_errors', '0');
error_reporting(E_ALL);
set_time_limit(0);

$options = getopt('', ['apply', 'sku:', 'max-parents:', 'help']);

function printUsage(): void
{
    $script = 'reconcile_woocommerce_variation_ids.php';
    echo "Usage:\n";
    echo "  php {$script} [--max-parents=10] [--sku=SKU] [--apply]\n\n";
    echo "Options:\n";
    echo "  --max-parents=N  Maximum parent products to inspect (1..100; default 10).\n";
    echo "  --sku=SKU        Inspect only this exact local SKU.\n";
    echo "  --apply          Write confirmed missing variation IDs to Pachin's database.\n";
    echo "  --help           Show this help.\n\n";
    echo "Without --apply, the script only reports what it would change.\n";
}

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

$apply = isset($options['apply']);
$skuFilter = isset($options['sku']) ? trim((string)$options['sku']) : '';

if (array_key_exists('sku', $options) && $skuFilter === '') {
    fwrite(STDERR, "Error: --sku must not be empty.\n");
    exit(2);
}

$maxParents = 10;
if (isset($options['max-parents'])) {
    $parsedMaxParents = filter_var($options['max-parents'], FILTER_VALIDATE_INT);
    if ($parsedMaxParents === false || $parsedMaxParents < 1 || $parsedMaxParents > 100) {
        fwrite(STDERR, "Error: --max-parents must be an integer from 1 to 100.\n");
        exit(2);
    }
    $maxParents = $parsedMaxParents;
}

try {
    require_once __DIR__ . '/../config/config.php';
    require_once __DIR__ . '/../config/Database.php';
    require_once __DIR__ . '/../services/WooCommerceService.php';

    $database = new Database();
    $db = $database->getConnection();
    if (!$db instanceof PDO) {
        throw new RuntimeException('Database connection could not be established.');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $sql = "
        SELECT
            pv.sku,
            pv.product_id AS central_product_id,
            pv.woocommerce_product_id AS variant_woocommerce_id,
            pv.full_name,
            p.woocommerce_product_id AS parent_woocommerce_id
        FROM product_variants pv
        INNER JOIN products p ON p.id = pv.product_id
        WHERE COALESCE(p.is_variable, 0) = 1
          AND (pv.woocommerce_product_id IS NULL OR pv.woocommerce_product_id = 0)
    ";

    $params = [];
    if ($skuFilter !== '') {
        $sql .= " AND pv.sku = :sku";
        $params['sku'] = $skuFilter;
    }
    $sql .= " ORDER BY pv.product_id ASC, pv.sku ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $missingRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $report = [
        'tool' => 'reconcile_woocommerce_variation_ids',
        'mode' => $apply ? 'apply' : 'dry_run',
        'generated_at' => date('Y-m-d H:i:s'),
        'candidate_count' => count($missingRows),
        'parent_groups_total' => 0,
        'parent_groups_processed' => 0,
        'parent_groups_deferred' => 0,
        'processed_candidate_count' => 0,
        'deferred_candidate_count' => 0,
        'status_counts' => [],
        'parents' => [],
    ];

    if (empty($missingRows)) {
        $report['message'] = $skuFilter !== ''
            ? 'No variable-product variation with a missing WooCommerce ID matched this SKU.'
            : 'No variable-product variations with missing WooCommerce IDs were found.';
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }

    // Group missing variants by their local parent product so the API is called per parent, not per SKU.
    $groupsByProductId = [];
    foreach ($missingRows as $row) {
        $centralProductId = (int)$row['central_product_id'];
        if (!isset($groupsByProductId[$centralProductId])) {
            $parentWooId = (int)($row['parent_woocommerce_id'] ?? 0);
            $groupsByProductId[$centralProductId] = [
                'central_product_id' => $centralProductId,
                'parent_woocommerce_id' => $parentWooId > 0 ? $parentWooId : null,
                'variants' => [],
            ];
        }
        $groupsByProductId[$centralProductId]['variants'][] = $row;
    }

    $allGroups = array_values($groupsByProductId);
    $groups = array_slice($allGroups, 0, $maxParents);
    $report['parent_groups_total'] = count($allGroups);
    $report['parent_groups_processed'] = count($groups);
    $report['parent_groups_deferred'] = max(0, count($allGroups) - count($groups));

    $woo = new WooCommerceService(
        WOOCOMMERCE_API_URL,
        WOOCOMMERCE_CONSUMER_KEY,
        WOOCOMMERCE_CONSUMER_SECRET
    );

    foreach ($groups as $group) {
        $centralProductId = (int)$group['central_product_id'];
        $parentWooId = (int)($group['parent_woocommerce_id'] ?? 0);

        $parentReport = [
            'central_product_id' => $centralProductId,
            'woocommerce_parent_id' => $parentWooId > 0 ? $parentWooId : null,
            'parent_status' => 'checking',
            'items' => [],
        ];

        if ($parentWooId < 1) {
            $parentReport['parent_status'] = 'missing_parent_woocommerce_id';
            foreach ($group['variants'] as $variant) {
                $parentReport['items'][] = [
                    'sku' => (string)$variant['sku'],
                    'status' => 'missing_parent_woocommerce_id',
                    'detail' => 'The local parent product has no WooCommerce product ID; no variation lookup was attempted.',
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        // Validate that the saved parent ID still exists and is a variable product.
        $remoteParent = $woo->getProductById($parentWooId);
        if (!is_array($remoteParent) || empty($remoteParent['id'])) {
            $httpCode = $woo->getLastHttpCode();
            $parentStatus = in_array($httpCode, [404, 410], true)
                ? 'parent_not_found_in_woocommerce'
                : 'parent_api_error';
            $parentReport['parent_status'] = $parentStatus;

            foreach ($group['variants'] as $variant) {
                $parentReport['items'][] = [
                    'sku' => (string)$variant['sku'],
                    'status' => $parentStatus,
                    'http_code' => $httpCode,
                    'detail' => 'WooCommerce did not return the expected parent product.',
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        if (($remoteParent['type'] ?? '') !== 'variable') {
            $parentReport['parent_status'] = 'parent_is_not_variable';
            foreach ($group['variants'] as $variant) {
                $parentReport['items'][] = [
                    'sku' => (string)$variant['sku'],
                    'status' => 'parent_is_not_variable',
                    'detail' => 'The saved WooCommerce parent ID does not identify a variable product.',
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        // Fetch all variations for this parent, with API pagination.
        $remoteVariations = [];
        $apiFailure = null;
        $maxPages = 100;

        for ($page = 1; $page <= $maxPages; $page++) {
            $endpoint = "/products/{$parentWooId}/variations?per_page=100&page={$page}";
            $pageData = $woo->makeApiCall($endpoint, 'GET');

            if ($pageData === false || !is_array($pageData) || ($pageData !== [] && !array_is_list($pageData))) {
                $apiFailure = [
                    'http_code' => $woo->getLastHttpCode(),
                    'detail' => 'WooCommerce variation-list request failed or returned an unexpected response.',
                ];
                break;
            }

            foreach ($pageData as $remoteVariation) {
                if (!is_array($remoteVariation) || empty($remoteVariation['id'])) {
                    continue;
                }

                // Defensively reject records explicitly belonging to a different parent.
                if (isset($remoteVariation['parent_id']) && (int)$remoteVariation['parent_id'] !== $parentWooId) {
                    continue;
                }

                $remoteVariations[] = $remoteVariation;
            }

            if (count($pageData) < 100) {
                break;
            }

            if ($page === $maxPages) {
                $apiFailure = [
                    'http_code' => $woo->getLastHttpCode(),
                    'detail' => 'Pagination safety limit reached; the parent may have more than 10,000 variations.',
                ];
            }
        }

        if ($apiFailure !== null) {
            $parentReport['parent_status'] = 'variation_api_error';
            foreach ($group['variants'] as $variant) {
                $parentReport['items'][] = [
                    'sku' => (string)$variant['sku'],
                    'status' => 'variation_api_error',
                    'http_code' => $apiFailure['http_code'],
                    'detail' => $apiFailure['detail'],
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        // Index variations by exact SKU. Duplicate WooCommerce SKUs are treated as ambiguous.
        $remoteBySku = [];
        foreach ($remoteVariations as $remoteVariation) {
            $remoteSku = (string)($remoteVariation['sku'] ?? '');
            if ($remoteSku === '') {
                continue;
            }
            $remoteBySku[$remoteSku][] = $remoteVariation;
        }

        $parentReport['parent_status'] = 'scanned';

        foreach ($group['variants'] as $variant) {
            $sku = (string)$variant['sku'];

            if ($sku === '') {
                $parentReport['items'][] = [
                    'sku' => '',
                    'status' => 'invalid_local_sku',
                    'detail' => 'The local SKU is empty; no mapping was attempted.',
                ];
                continue;
            }

            $matches = $remoteBySku[$sku] ?? [];
            if (count($matches) === 0) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'status' => 'not_found_under_parent',
                    'detail' => 'No variation with this exact SKU was found under the saved WooCommerce parent.',
                ];
                continue;
            }

            if (count($matches) !== 1) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'status' => 'ambiguous_woocommerce_sku',
                    'detail' => 'More than one variation under this parent has the same SKU; no ID was selected.',
                    'matching_woocommerce_ids' => array_values(array_map(
                        static fn(array $match): int => (int)$match['id'],
                        $matches
                    )),
                ];
                continue;
            }

            $wooVariationId = (int)($matches[0]['id'] ?? 0);
            if ($wooVariationId < 1) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'status' => 'invalid_woocommerce_variation_id',
                    'detail' => 'The matched variation did not contain a valid numeric ID.',
                ];
                continue;
            }

            // Never assign a WooCommerce variation ID already mapped to another local SKU.
            $conflictStmt = $db->prepare("
                SELECT sku
                FROM product_variants
                WHERE woocommerce_product_id = :woo_id
                  AND sku <> :sku
                LIMIT 1
            ");
            $conflictStmt->execute(['woo_id' => $wooVariationId, 'sku' => $sku]);
            $otherSku = $conflictStmt->fetchColumn();

            if ($otherSku !== false) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'status' => 'woocommerce_id_already_mapped',
                    'woocommerce_variation_id' => $wooVariationId,
                    'detail' => 'This WooCommerce ID is already assigned locally to a different SKU.',
                    'existing_local_sku' => (string)$otherSku,
                ];
                continue;
            }

            $parentReport['items'][] = [
                'sku' => $sku,
                'status' => $apply ? 'ready_to_update' : 'would_reconcile',
                'woocommerce_variation_id' => $wooVariationId,
                'detail' => $apply
                    ? 'Exact unique SKU match found; waiting for the guarded database update.'
                    : 'Exact unique SKU match found. Dry-run only; no database change was made.',
            ];
        }

        $report['parents'][] = $parentReport;
    }

    // All WooCommerce reads finish before any database writes begin.
    if ($apply) {
        $hasUpdates = false;
        foreach ($report['parents'] as $parent) {
            foreach ($parent['items'] as $item) {
                if (($item['status'] ?? '') === 'ready_to_update') {
                    $hasUpdates = true;
                    break 2;
                }
            }
        }

        if ($hasUpdates) {
            try {
                $db->beginTransaction();

                $conflictStmt = $db->prepare("
                    SELECT sku
                    FROM product_variants
                    WHERE woocommerce_product_id = :woo_id
                      AND sku <> :sku
                    LIMIT 1
                ");
                $updateStmt = $db->prepare("
                    UPDATE product_variants
                    SET woocommerce_product_id = :woo_id
                    WHERE sku = :sku
                      AND (woocommerce_product_id IS NULL OR woocommerce_product_id = 0)
                ");

                foreach ($report['parents'] as &$parentReport) {
                    foreach ($parentReport['items'] as &$item) {
                        if (($item['status'] ?? '') !== 'ready_to_update') {
                            continue;
                        }

                        $sku = (string)$item['sku'];
                        $wooVariationId = (int)$item['woocommerce_variation_id'];

                        // Re-check for conflicts immediately before writing.
                        $conflictStmt->execute(['woo_id' => $wooVariationId, 'sku' => $sku]);
                        $otherSku = $conflictStmt->fetchColumn();

                        if ($otherSku !== false) {
                            $item['status'] = 'woocommerce_id_already_mapped';
                            $item['existing_local_sku'] = (string)$otherSku;
                            $item['detail'] = 'A conflicting mapping appeared before the database update; no change was made.';
                            continue;
                        }

                        $updateStmt->execute(['woo_id' => $wooVariationId, 'sku' => $sku]);
                        if ($updateStmt->rowCount() === 1) {
                            $item['status'] = 'reconciled';
                            $item['detail'] = 'WooCommerce variation ID saved to product_variants.';
                        } else {
                            $item['status'] = 'database_changed_since_scan';
                            $item['detail'] = 'The local row no longer has an empty WooCommerce ID; it was left unchanged.';
                        }
                    }
                    unset($item);
                }
                unset($parentReport);

                $db->commit();
            } catch (Throwable $writeError) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }

                foreach ($report['parents'] as &$parentReport) {
                    foreach ($parentReport['items'] as &$item) {
                        if (in_array($item['status'] ?? '', ['ready_to_update', 'reconciled', 'database_changed_since_scan'], true)) {
                            $item['status'] = 'apply_rolled_back';
                            $item['detail'] = 'The database transaction failed; all changes from this apply run were rolled back.';
                        }
                    }
                    unset($item);
                }
                unset($parentReport);

                $report['apply_error'] = $writeError->getMessage();
            }
        }
    }

    // Build counters from the final per-SKU statuses.
    $statusCounts = [];
    $processedCandidateCount = 0;
    foreach ($report['parents'] as $parentReport) {
        foreach ($parentReport['items'] as $item) {
            $status = (string)($item['status'] ?? 'unknown');
            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            $processedCandidateCount++;
        }
    }

    $report['status_counts'] = $statusCounts;
    $report['processed_candidate_count'] = $processedCandidateCount;
    $report['deferred_candidate_count'] = max(0, count($missingRows) - $processedCandidateCount);

    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;

    if (isset($report['apply_error'])) {
        exit(2);
    }
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Fatal error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
