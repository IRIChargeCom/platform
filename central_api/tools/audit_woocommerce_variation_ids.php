<?php
declare(strict_types=1);

/**
 * Audit and optionally reconcile saved WooCommerce variation IDs.
 *
 * CLI-only. Read-only by default. Any write requires --apply and an exact,
 * unique SKU match under the mapped variable parent.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This maintenance tool is CLI-only.\n");
}

ini_set('display_errors', '0');
error_reporting(E_ALL);
set_time_limit(0);

$options = getopt('', ['apply', 'sku:', 'max-parents:', 'offset-parents:', 'help']);

function printUsage(): void
{
    $script = 'audit_woocommerce_variation_ids.php';
    echo "Usage:\n";
    echo "  php {$script} [--max-parents=10] [--offset-parents=0] [--sku=SKU] [--apply]\n\n";
    echo "Options:\n";
    echo "  --max-parents=N     Maximum parent products to inspect (1..100; default 10).\n";
    echo "  --offset-parents=N  Skip this many parent groups (default 0).\n";
    echo "  --sku=SKU           Inspect one exact local SKU and its parent.\n";
    echo "  --apply             Save only exact, unique SKU-to-ID corrections.\n";
    echo "  --help              Show this help.\n\n";
    echo "Without --apply, the script is read-only.\n";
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
    $value = filter_var($options['max-parents'], FILTER_VALIDATE_INT);
    if ($value === false || $value < 1 || $value > 100) {
        fwrite(STDERR, "Error: --max-parents must be an integer from 1 to 100.\n");
        exit(2);
    }
    $maxParents = $value;
}

$offsetParents = 0;
if (isset($options['offset-parents'])) {
    $value = filter_var($options['offset-parents'], FILTER_VALIDATE_INT);
    if ($value === false || $value < 0 || $value > 1000000) {
        fwrite(STDERR, "Error: --offset-parents must be an integer from 0 to 1000000.\n");
        exit(2);
    }
    $offsetParents = $value;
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

    // Audit all local variants of variable products, not only rows with blank IDs.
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
    ";
    $params = [];
    if ($skuFilter !== '') {
        $sql .= " AND pv.sku = :sku";
        $params['sku'] = $skuFilter;
    }
    $sql .= " ORDER BY pv.product_id ASC, pv.sku ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $localRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $report = [
        'tool' => 'audit_woocommerce_variation_ids',
        'mode' => $apply ? 'apply' : 'dry_run',
        'generated_at' => date('Y-m-d H:i:s'),
        'candidate_count' => count($localRows),
        'parent_groups_total' => 0,
        'parent_groups_offset' => $offsetParents,
        'parent_groups_skipped_before_offset' => 0,
        'parent_groups_processed' => 0,
        'parent_groups_deferred_after_batch' => 0,
        'variants_in_selected_parent_batch' => 0,
        'processed_candidate_count' => 0,
        'deferred_candidate_count' => 0,
        'summary' => [],
        'status_counts' => [],
        'parents' => [],
    ];

    if (empty($localRows)) {
        $report['message'] = $skuFilter !== ''
            ? 'No variable-product variant matched this exact local SKU.'
            : 'No local variants belonging to variable products were found.';
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    }

    $groupsByProductId = [];
    foreach ($localRows as $row) {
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
    $groups = array_slice($allGroups, $offsetParents, $maxParents);
    $report['parent_groups_total'] = count($allGroups);
    $report['parent_groups_skipped_before_offset'] = min($offsetParents, count($allGroups));
    $report['parent_groups_processed'] = count($groups);
    $report['parent_groups_deferred_after_batch'] = max(
        0,
        count($allGroups) - min(count($allGroups), $offsetParents + count($groups))
    );
    $selectedVariantCount = 0;
    foreach ($groups as $selectedGroup) {
        $selectedVariantCount += count($selectedGroup['variants']);
    }
    $report['variants_in_selected_parent_batch'] = $selectedVariantCount;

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
                    'current_woocommerce_id' => !empty($variant['variant_woocommerce_id'])
                        ? (int)$variant['variant_woocommerce_id'] : null,
                    'status' => 'missing_parent_woocommerce_id',
                    'detail' => 'The local parent has no WooCommerce ID, so its remote variations cannot safely be enumerated.',
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        $remoteParent = $woo->getProductById($parentWooId);
        if (!is_array($remoteParent) || empty($remoteParent['id'])) {
            $httpCode = $woo->getLastHttpCode();
            $status = in_array($httpCode, [404, 410], true)
                ? 'parent_not_found_in_woocommerce'
                : 'parent_api_error';
            $parentReport['parent_status'] = $status;

            foreach ($group['variants'] as $variant) {
                $parentReport['items'][] = [
                    'sku' => (string)$variant['sku'],
                    'current_woocommerce_id' => !empty($variant['variant_woocommerce_id'])
                        ? (int)$variant['variant_woocommerce_id'] : null,
                    'status' => $status,
                    'http_code' => $httpCode,
                    'detail' => 'WooCommerce did not return the saved parent product.',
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

        // Fetch all variations beneath this parent, page by page.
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
                    'current_woocommerce_id' => !empty($variant['variant_woocommerce_id'])
                        ? (int)$variant['variant_woocommerce_id'] : null,
                    'status' => 'variation_api_error',
                    'http_code' => $apiFailure['http_code'],
                    'detail' => $apiFailure['detail'],
                ];
            }
            $report['parents'][] = $parentReport;
            continue;
        }

        $remoteBySku = [];
        $remoteById = [];
        foreach ($remoteVariations as $remoteVariation) {
            $remoteId = (int)$remoteVariation['id'];
            $remoteById[$remoteId] = $remoteVariation;
            $remoteSku = (string)($remoteVariation['sku'] ?? '');
            if ($remoteSku !== '') {
                $remoteBySku[$remoteSku][] = $remoteVariation;
            }
        }

        $parentReport['parent_status'] = 'scanned';

        foreach ($group['variants'] as $variant) {
            $sku = (string)$variant['sku'];
            $currentWooId = (int)($variant['variant_woocommerce_id'] ?? 0);

            if ($sku === '') {
                $parentReport['items'][] = [
                    'sku' => '',
                    'current_woocommerce_id' => $currentWooId ?: null,
                    'status' => 'invalid_local_sku',
                    'detail' => 'The local SKU is empty; no mapping was attempted.',
                ];
                continue;
            }

            $matches = $remoteBySku[$sku] ?? [];
            if (count($matches) === 0) {
                if ($currentWooId > 0 && isset($remoteById[$currentWooId])) {
                    $idVariation = $remoteById[$currentWooId];
                    $parentReport['items'][] = [
                        'sku' => $sku,
                        'current_woocommerce_id' => $currentWooId,
                        'status' => 'stored_id_sku_mismatch',
                        'woocommerce_sku_for_stored_id' => (string)($idVariation['sku'] ?? ''),
                        'detail' => 'The saved ID exists under this parent, but its WooCommerce SKU differs from the local SKU. No automatic correction is safe because the expected SKU was not found.',
                    ];
                } elseif ($currentWooId > 0) {
                    $parentReport['items'][] = [
                        'sku' => $sku,
                        'current_woocommerce_id' => $currentWooId,
                        'status' => 'stored_id_not_found_under_parent',
                        'detail' => 'The saved ID does not appear under this parent, and the exact local SKU was not found among its variations.',
                    ];
                } else {
                    $parentReport['items'][] = [
                        'sku' => $sku,
                        'current_woocommerce_id' => null,
                        'status' => 'missing_local_id_remote_not_found',
                        'detail' => 'No exact SKU match was found under the saved parent.',
                    ];
                }
                continue;
            }

            if (count($matches) !== 1) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'current_woocommerce_id' => $currentWooId ?: null,
                    'status' => 'ambiguous_woocommerce_sku',
                    'matching_woocommerce_ids' => array_values(array_map(
                        static fn(array $match): int => (int)$match['id'],
                        $matches
                    )),
                    'detail' => 'More than one variation under this parent has the exact SKU; no ID was selected.',
                ];
                continue;
            }

            $expectedWooId = (int)$matches[0]['id'];
            if ($expectedWooId < 1) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'current_woocommerce_id' => $currentWooId ?: null,
                    'status' => 'invalid_remote_id',
                    'detail' => 'The matched WooCommerce variation did not contain a valid numeric ID.',
                ];
                continue;
            }

            if ($currentWooId === $expectedWooId) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'current_woocommerce_id' => $currentWooId,
                    'status' => 'valid_mapping',
                    'detail' => 'The stored ID equals the ID of the exact SKU returned under the expected parent.',
                ];
                continue;
            }

            $conflictStmt = $db->prepare("
                SELECT sku
                FROM product_variants
                WHERE woocommerce_product_id = :woo_id
                  AND sku <> :sku
                LIMIT 1
            ");
            $conflictStmt->execute(['woo_id' => $expectedWooId, 'sku' => $sku]);
            $otherSku = $conflictStmt->fetchColumn();

            if ($otherSku !== false) {
                $parentReport['items'][] = [
                    'sku' => $sku,
                    'current_woocommerce_id' => $currentWooId ?: null,
                    'expected_woocommerce_id' => $expectedWooId,
                    'status' => 'expected_id_mapped_to_other_local_sku',
                    'existing_local_sku' => (string)$otherSku,
                    'detail' => 'The exact remote SKU match points to an ID already assigned locally to another SKU; no update was proposed.',
                ];
                continue;
            }

            $parentReport['items'][] = [
                'sku' => $sku,
                'current_woocommerce_id' => $currentWooId ?: null,
                'expected_woocommerce_id' => $expectedWooId,
                'status' => $apply ? 'ready_to_update' : ($currentWooId > 0 ? 'would_repair_stale_id' : 'would_fill_missing_id'),
                'detail' => $apply
                    ? 'Exact unique SKU match found; the guarded database update is pending.'
                    : ($currentWooId > 0
                        ? 'The saved ID differs from the ID returned for the exact SKU. Dry-run only.'
                        : 'The local ID is blank but WooCommerce has one exact matching variation. Dry-run only.'),
            ];
        }

        $report['parents'][] = $parentReport;
    }

    // Perform writes only when --apply is explicitly supplied.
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
                    SET woocommerce_product_id = :new_woo_id
                    WHERE sku = :sku
                      AND COALESCE(woocommerce_product_id, 0) = :expected_old_woo_id
                ");

                foreach ($report['parents'] as &$parentReport) {
                    foreach ($parentReport['items'] as &$item) {
                        if (($item['status'] ?? '') !== 'ready_to_update') {
                            continue;
                        }

                        $sku = (string)$item['sku'];
                        $newWooId = (int)$item['expected_woocommerce_id'];
                        $oldWooId = (int)($item['current_woocommerce_id'] ?? 0);

                        $conflictStmt->execute(['woo_id' => $newWooId, 'sku' => $sku]);
                        $otherSku = $conflictStmt->fetchColumn();
                        if ($otherSku !== false) {
                            $item['status'] = 'expected_id_mapped_to_other_local_sku';
                            $item['existing_local_sku'] = (string)$otherSku;
                            $item['detail'] = 'A conflicting local mapping exists; no update was made.';
                            continue;
                        }

                        $updateStmt->execute([
                            'new_woo_id' => $newWooId,
                            'sku' => $sku,
                            'expected_old_woo_id' => $oldWooId,
                        ]);

                        if ($updateStmt->rowCount() === 1) {
                            $item['status'] = 'reconciled';
                            $item['detail'] = 'The verified WooCommerce variation ID was saved to product_variants.';
                        } else {
                            $item['status'] = 'database_changed_since_scan';
                            $item['detail'] = 'The local ID changed after scanning; the row was left unchanged.';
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
                            $item['detail'] = 'The database transaction failed; all updates from this apply run were rolled back.';
                        }
                    }
                    unset($item);
                }
                unset($parentReport);
                $report['apply_error'] = $writeError->getMessage();
            }
        }
    }

    // Build full-catalog counters, but only return discrepancies to keep output readable.
    $statusCounts = [];
    $processed = 0;
    $parentsScanned = 0;
    $parentsWithErrors = 0;
    $variantsComparedBySku = 0;
    $validMappings = 0;
    $variantsWithDiscrepancies = 0;
    $variantsNotComparedDueToParentError = 0;
    $discrepantParents = [];

    foreach ($report['parents'] as $parent) {
        $parentStatus = (string)($parent['parent_status'] ?? 'unknown');
        $isParentScanned = ($parentStatus === 'scanned');

        if ($isParentScanned) {
            $parentsScanned++;
        } else {
            $parentsWithErrors++;
        }

        $discrepantItems = [];
        foreach ($parent['items'] as $item) {
            $status = (string)($item['status'] ?? 'unknown');
            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            $processed++;

            // Count all exact-SKU comparisons, including valid mappings.
            if ($isParentScanned && $status !== 'invalid_local_sku') {
                $variantsComparedBySku++;
            }

            if ($status === 'valid_mapping') {
                $validMappings++;
                continue;
            }

            if ($isParentScanned) {
                if ($status !== 'invalid_local_sku') {
                    $variantsWithDiscrepancies++;
                }
            } else {
                $variantsNotComparedDueToParentError++;
            }

            // Keep only discrepant SKUs in the detailed output.
            $discrepantItems[] = $item;
        }

        // A scanned parent with all valid mappings has no useful detail to print.
        if (!empty($discrepantItems) || !$isParentScanned) {
            $parent['items'] = $discrepantItems;
            $discrepantParents[] = $parent;
        }
    }

    $report['summary'] = [
        'variants_in_catalog_scope' => count($localRows),
        'variants_in_selected_parent_batch' => $selectedVariantCount,
        'parents_in_catalog_scope' => count($allGroups),
        'parents_scanned_successfully' => $parentsScanned,
        'parents_with_parent_or_api_errors' => $parentsWithErrors,
        'variants_compared_by_exact_sku' => $variantsComparedBySku,
        'valid_mappings' => $validMappings,
        'variants_with_mapping_discrepancies' => $variantsWithDiscrepancies,
        'variants_not_compared_due_to_parent_or_api_error' => $variantsNotComparedDueToParentError,
        'discrepancy_items_returned' => array_sum(array_map(
            static fn(array $parent): int => count($parent['items']),
            $discrepantParents
        )),
        'parent_groups_deferred_after_batch' => $report['parent_groups_deferred_after_batch'],
    ];

    $report['status_counts'] = $statusCounts;
    $report['processed_candidate_count'] = $processed;
    $report['deferred_candidate_count'] = max(0, count($localRows) - $selectedVariantCount);
    $report['parents'] = $discrepantParents;

    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(isset($report['apply_error']) ? 2 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Fatal error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
