<?php
/**
 * Pachin - Atria Product Prompt Test
 *
 * Purpose:
 * - Load one real product variant by SKU.
 * - Load its real tags from the database.
 * - Send ONLY verified product data to Atria.
 * - Test a strict anti-hallucination product-description prompt.
 *
 * Usage:
 *   1) Open the URL with sku + api_key. This first page MUST load without calling Atria.
 *   2) Review the product data, prompt, and payload.
 *   3) Click the "Send to Atria" button to execute the billable request.
 *
 * This is a diagnostic endpoint and can trigger a billable Atria request.
 * Delete or restrict it after testing.
 */

declare(strict_types=1);

ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);

header('Content-Type: text/html; charset=UTF-8');

// Protect this billable diagnostic endpoint with the existing UI API key.
require_once __DIR__ . '/../config/config.php';

$submittedKey = $_SERVER['HTTP_X_API_KEY'] ?? $_GET['api_key'] ?? '';
if (!defined('UI_API_KEY') || !is_string($submittedKey) || !hash_equals(UI_API_KEY, $submittedKey)) {
    http_response_code(401);
    echo '<h1>401 Unauthorized</h1>';
    echo '<p>Provide the existing UI API key using the X-API-Key header or the api_key query parameter.</p>';
    exit;
}

$sku = trim((string)($_GET['sku'] ?? 'SHMR-11-10-3334'));

if ($sku === '') {
    http_response_code(400);
    echo '<h1>SKU is required.</h1>';
    exit;
}

require_once __DIR__ . '/../config/Database.php';

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function renderPre($value): void {
    echo '<pre style="white-space:pre-wrap;direction:rtl;text-align:right;background:#f6f6f6;padding:15px;border:1px solid #ddd;border-radius:6px;">';
    echo h($value);
    echo '</pre>';
}

function renderJson($value): void {
    renderPre(json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function elapsed(float $start): string {
    return number_format(microtime(true) - $start, 4) . ' sec';
}

$testStartedAt = microtime(true);

echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8">';
echo '<title>Pachin Atria Product Prompt Test</title>';
echo '<style>
body{font-family:Tahoma,Arial,sans-serif;max-width:1200px;margin:30px auto;padding:0 20px;line-height:1.8}
h1,h2{border-bottom:1px solid #ddd;padding-bottom:8px}
.ok{color:green}.warn{color:#b36b00}.err{color:#b00020}
table{border-collapse:collapse;width:100%;margin:15px 0}
td,th{border:1px solid #ddd;padding:8px;text-align:right}
th{background:#f3f3f3}
pre{direction:ltr;text-align:left;overflow:auto}
.rtl-pre{direction:rtl;text-align:right}
</style></head><body>';

echo '<h1>🧪 Pachin Atria Product Prompt Test</h1>';
echo '<p><strong>SKU:</strong> ' . h($sku) . '</p>';

try {
    // ------------------------------------------------------------
    // 1. Load product data directly from the Pachin database.
    // ------------------------------------------------------------
    $step = microtime(true);

    $database = new Database();
    $db = $database->getConnection();

    $stmt = $db->prepare(
        "SELECT
            pv.sku,
            pv.ItemCode,
            pv.full_name,
            pv.size,
            pv.sales_type,
            pv.pack_size,
            pv.purchase_price,
            pv.base_selling_price,
            pv.wholesale_selling_price,
            pv.gender,
            pv.age_group,
            pv.updated_at,
            p.id AS product_id,
            p.category_id,
            p.description,
            b.id AS brand_id,
            b.name AS brand_name,
            m.id AS model_id,
            m.name AS model_name,
            c.id AS color_id,
            c.name AS color_name,
            cat.name AS category_name
         FROM product_variants pv
         JOIN products p ON pv.product_id = p.id
         JOIN brands b ON p.brand_id = b.id
         JOIN models m ON p.model_id = m.id
         LEFT JOIN colors c ON pv.color_id = c.id
         LEFT JOIN categories cat ON p.category_id = cat.id
         WHERE pv.sku = :sku
         LIMIT 1"
    );

    $stmt->execute([':sku' => $sku]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    echo '<h2>1. Product Data</h2>';

    if (!$product) {
        echo '<p class="err"><strong>Product not found.</strong></p>';
        exit;
    }

    echo '<p class="ok">✓ Product loaded from database in ' . elapsed($step) . '</p>';
    renderJson($product);

    // ------------------------------------------------------------
    // 2. Load real tags attached to this SKU.
    // ------------------------------------------------------------
    $step = microtime(true);

    $tagStmt = $db->prepare(
        "SELECT t.id, t.name
         FROM tags t
         JOIN taggables tg ON t.id = tg.tag_id
         WHERE tg.taggable_type = 'variant'
           AND tg.taggable_id = :sku
         ORDER BY t.name ASC"
    );

    $tagStmt->execute([':sku' => $sku]);
    $tags = $tagStmt->fetchAll(PDO::FETCH_ASSOC);

    $tagNames = array_values(array_filter(array_map(
        static fn($tag) => trim((string)($tag['name'] ?? '')),
        $tags
    )));

    echo '<h2>2. Product Tags</h2>';
    echo '<p class="ok">✓ Tags loaded in ' . elapsed($step) . '</p>';
    renderJson($tags);

    // ------------------------------------------------------------
    // 3. Build a VERIFIED FACTS object.
    //
    // Important:
    // Variant-specific fields such as size/color are included for
    // analysis, but the prompt explicitly forbids using them in
    // the final main-product description.
    // ------------------------------------------------------------
    $verifiedFacts = [
        'product_name' => $product['full_name'] ?? '',
        'brand' => $product['brand_name'] ?? '',
        'model' => $product['model_name'] ?? '',
        'category' => $product['category_name'] ?? '',
        'gender' => $product['gender'] ?? '',
        'age_group' => $product['age_group'] ?? '',
        'tags' => $tagNames,
        'existing_description' => $product['description'] ?? '',
        'variant_context' => [
            'sku' => $product['sku'] ?? '',
            'color' => $product['color_name'] ?? '',
            'size' => $product['size'] ?? ''
        ]
    ];

    echo '<h2>3. Verified Facts Sent to AI</h2>';
    renderJson($verifiedFacts);

    // ------------------------------------------------------------
    // 4. Strict prompt.
    // ------------------------------------------------------------
    $productName = trim((string)($product['full_name'] ?? ''));
    $brand = trim((string)($product['brand_name'] ?? ''));
    $model = trim((string)($product['model_name'] ?? ''));
    $category = trim((string)($product['category_name'] ?? ''));
    $gender = trim((string)($product['gender'] ?? ''));
    $ageGroup = trim((string)($product['age_group'] ?? ''));
    $existingDescription = trim((string)($product['description'] ?? ''));

    $tagsText = empty($tagNames)
        ? 'هیچ تگی ثبت نشده است.'
        : implode('، ', $tagNames);

    $prompt = <<<PROMPT
نقش:
تو یک کپی‌رایتر حرفه‌ای و متخصص SEO برای فروشگاه اینترنتی کفش و صندل در ایران هستی.

مأموریت:
برای محصول زیر یک توضیحات محصول فارسی و قابل انتشار در فروشگاه بنویس.

قانون اصلی و غیرقابل‌مذاکره:
فقط و فقط از اطلاعاتی که در بخش «داده‌های قطعی محصول» ارائه شده استفاده کن.
حق نداری هیچ ویژگی، جنس، فناوری، مزیت، کاربرد یا ادعایی را از دانش عمومی، حدس، نام محصول، شناخت مدل یا تصور خودت اضافه کنی.

اگر یک ویژگی صراحتاً در داده‌های قطعی وجود ندارد:
- آن را ننویس.
- درباره آن حدس نزن.
- آن را با عباراتی مثل «احتمالاً»، «به نظر می‌رسد» یا «معمولاً» هم اضافه نکن.

نمونه ویژگی‌هایی که فقط در صورت وجود صریح در داده‌های قطعی مجاز هستند:
EVA، چرم، پارچه، کفی طبی، ضدلغزش، ضدآب، قابل شستشو، تهویه، ارگونومیک، سبک، انعطاف‌پذیر، ضربه‌گیر، دوام بالا و هر ویژگی فنی دیگر.

تفاوت مهم:
«کودکانه بودن» فقط زمانی مجاز است که در دسته‌بندی یا رده سنی/جنسیت داده شده باشد.
«راحتی» یا «سبکی» را فقط در صورت وجود در داده‌های قطعی بنویس.

داده‌های قطعی محصول:
- نام محصول: {$productName}
- برند: {$brand}
- مدل: {$model}
- دسته‌بندی: {$category}
- جنسیت: {$gender}
- رده سنی: {$ageGroup}
- تگ‌ها/ویژگی‌های ثبت‌شده: {$tagsText}
- توضیحات قبلی ثبت‌شده در دیتابیس: {$existingDescription}

قواعد مربوط به واریانت:
این توضیحات برای صفحه اصلی محصول است و باید برای تمام رنگ‌ها و سایزهای آن قابل استفاده باشد.
بنابراین SKU، رنگ و سایز این واریانت را در متن نهایی ذکر نکن.

قانون مهم درباره توضیحات قبلی:
توضیحات قبلی فقط یک منبع داده محسوب می‌شود.
اگر در آن ادعایی وجود دارد که با سایر داده‌های قطعی پشتیبانی نمی‌شود، آن ادعا را به عنوان واقعیت جدید گسترش نده.

ساختار خروجی:
1. <h2>عنوان جذاب شامل نام محصول</h2>
2. <p>مقدمه کوتاه و طبیعی</p>
3. <h3>ویژگی‌های برجسته:</h3>
4. <ul>ویژگی‌هایی که فقط از داده‌های قطعی قابل اثبات هستند</ul>
5. <h3>چرا این محصول را بخریم؟</h3>
6. <p>جمع‌بندی و ارزش خرید فقط بر اساس ویژگی‌های اثبات‌شده</p>

قواعد نوشتاری:
- فارسی روان و طبیعی.
- لحن حرفه‌ای، صمیمی و فروشگاهی.
- از اغراق و ادعاهای پزشکی/سلامتی خودداری کن مگر اینکه صراحتاً در داده‌های قطعی ثبت شده باشد.
- از سایز و رنگ خاص استفاده نکن.
- هیچ منبع، لینک، یادداشت یا توضیح خارج از HTML ننویس.
- هیچ Markdown و هیچ code fence ننویس.
- خروجی فقط HTML تمیز باشد.

قبل از نوشتن، هر ادعای فنی را با داده‌های قطعی تطبیق بده. اگر منبعی برای یک ادعا نداری، آن ادعا را حذف کن.
PROMPT;

    echo '<h2>4. Exact Prompt Sent to Atria</h2>';
    renderPre($prompt);

    // ------------------------------------------------------------
    // 5. Build the Atria payload and STOP before making the request.
    //
    // The first page load is intentionally non-billable. This lets us
    // verify that PHP, config, database, product data, prompt and payload
    // all load correctly before the user starts the AI request.
    // ------------------------------------------------------------
    if (!defined('ATRIA_API_KEY') || ATRIA_API_KEY === '') {
        throw new RuntimeException('ATRIA_API_KEY is missing from config.');
    }

    $apiUrl = defined('ATRIA_API_URL')
        ? ATRIA_API_URL
        : 'https://api.atria-asi.ai/v1/chat/completions';

    $modelName = defined('ATRIA_MODEL')
        ? ATRIA_MODEL
        : 'Atria-Dawn-Preview';

    $payload = [
        'model' => $modelName,
        'messages' => [
            [
                'role' => 'user',
                'content' => $prompt
            ]
        ]
    ];

    $jsonPayload = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    if ($jsonPayload === false) {
        throw new RuntimeException('Failed to encode Atria payload.');
    }

    echo '<h2>5. Atria Request Preview</h2>';
    echo '<table>';
    echo '<tr><th>Provider</th><td>Atria</td></tr>';
    echo '<tr><th>Model</th><td>' . h($modelName) . '</td></tr>';
    echo '<tr><th>API URL</th><td>' . h($apiUrl) . '</td></tr>';
    echo '<tr><th>Payload size</th><td>' . number_format(strlen($jsonPayload)) . ' bytes</td></tr>';
    echo '</table>';

    echo '<h3>Exact JSON Payload</h3>';
    renderPre($jsonPayload);

    $isRunRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
        && (string)($_POST['action'] ?? '') === 'run';

    if (!$isRunRequest) {
        echo '<div style="margin:25px 0;padding:20px;border:2px solid #198754;background:#f0fff5;border-radius:8px;">';
        echo '<h2 style="border:0;color:#198754;">✓ Initial test page loaded successfully</h2>';
        echo '<p>PHP, configuration, database connection, product data, tags, prompt and Atria payload have loaded successfully.</p>';
        echo '<p><strong>No Atria request has been sent yet.</strong></p>';
        echo '<button type="button" id="runAtriaBtn" style="font-size:18px;padding:12px 28px;cursor:pointer;">';
        echo '🚀 Send Payload to Atria and Run Test';
        echo '</button>';
        echo '<div id="atriaLiveStatus" style="margin-top:15px;"></div>';
        echo '<div id="atriaResult" style="margin-top:20px;"></div>';
        echo '<script>
        (function () {
            const btn = document.getElementById("runAtriaBtn");
            const status = document.getElementById("atriaLiveStatus");
            const result = document.getElementById("atriaResult");
            if (!btn) return;
            btn.addEventListener("click", async function () {
                btn.disabled = true;
                status.innerHTML = "<div style=\"padding:15px;border:1px solid #e0a800;background:#fff8e1;border-radius:6px;\">درخواست به Atria ارسال شد... منتظر پاسخ هستیم.</div>";
                result.innerHTML = "";
                const started = performance.now();
                const url = new URL(window.location.href);
                const apiKey = url.searchParams.get("api_key") || "";
                url.searchParams.delete("api_key");
                try {
                    const response = await fetch(url.toString(), {
                        method: "POST",
                        headers: {
                            "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
                            "X-API-Key": apiKey
                        },
                        body: "action=run",
                        credentials: "same-origin"
                    });
                    const elapsed = ((performance.now() - started) / 1000).toFixed(2);
                    const html = await response.text();
                    status.innerHTML = "<div style=\"padding:15px;border:1px solid #198754;background:#f0fff5;border-radius:6px;\">پاسخ دریافت شد — زمان مرورگر: " + elapsed + " sec</div>";
                    result.innerHTML = html;
                    result.scrollIntoView({behavior:"smooth", block:"start"});
                    btn.disabled = false;
                } catch (error) {
                    status.innerHTML = "<div style=\"padding:15px;border:1px solid #b00020;background:#fff0f0;color:#b00020;border-radius:6px;\">خطا در دریافت پاسخ: " + String(error) + "</div>";
                    btn.disabled = false;
                }
            });
        })();
        </script>';
        echo '</div>';

        echo '<h2>6. Status</h2>';
        echo '<p class="ok">✓ Ready. Click the button above when you want to start the billable Atria request.</p>';
    } else {
        echo '<h2>6. Atria Request Execution</h2>';
        echo '<p class="warn">The Atria request has started. The result will be placed below when the response arrives.</p>';

        $requestStartedAt = microtime(true);

        $ch = curl_init($apiUrl);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . ATRIA_API_KEY,
                'Accept: application/json'
            ],
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120
        ]);

        $response = curl_exec($ch);

        $requestTime = microtime(true) - $requestStartedAt;

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $dnsTime = curl_getinfo($ch, CURLINFO_NAMELOOKUP_TIME);
        $connectTime = curl_getinfo($ch, CURLINFO_CONNECT_TIME);
        $preTransferTime = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME);
        $ttfb = curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME);
        $totalCurlTime = curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        $responseSize = curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
        $curlError = curl_error($ch);
        $curlErrorNo = curl_errno($ch);

        curl_close($ch);

        echo '<h2>7. Request Timing</h2>';
        echo '<table>';
        echo '<tr><th>DNS lookup</th><td>' . number_format((float)$dnsTime, 4) . ' sec</td></tr>';
        echo '<tr><th>Connection</th><td>' . number_format((float)$connectTime, 4) . ' sec</td></tr>';
        echo '<tr><th>Pre-transfer</th><td>' . number_format((float)$preTransferTime, 4) . ' sec</td></tr>';
        echo '<tr><th>Time to First Byte (TTFB)</th><td>' . number_format((float)$ttfb, 4) . ' sec</td></tr>';
        echo '<tr><th>Total cURL time</th><td>' . number_format((float)$totalCurlTime, 4) . ' sec</td></tr>';
        echo '<tr><th>Measured request</th><td>' . number_format($requestTime, 4) . ' sec</td></tr>';
        echo '<tr><th>HTTP status</th><td>' . h($httpCode) . '</td></tr>';
        echo '<tr><th>Response size</th><td>' . number_format((float)$responseSize) . ' bytes</td></tr>';
        echo '</table>';

        if ($curlErrorNo !== 0) {
            throw new RuntimeException('Atria cURL error #' . $curlErrorNo . ': ' . $curlError);
        }

        echo '<h2>8. Raw Atria Response</h2>';
        renderPre($response);

        $decoded = json_decode((string)$response, true);

        if (!is_array($decoded)) {
            throw new RuntimeException('Atria response is not valid JSON: ' . json_last_error_msg());
        }

        $answer = $decoded['choices'][0]['message']['content'] ?? '';

        echo '<h2>9. Generated HTML</h2>';
        if ($answer === '') {
            echo '<p class="err">No text found at choices[0].message.content.</p>';
        } else {
            echo '<div style="border:1px solid #ddd;padding:20px;background:#fff;">';
            echo $answer;
            echo '</div>';
        }

        echo '<h2>10. AI Output (Escaped / Exact)</h2>';
        renderPre($answer);

        // ------------------------------------------------------------
        // 6. Simple automatic checks for hallucination risk.
        // ------------------------------------------------------------
        $lowerAnswer = mb_strtolower($answer, 'UTF-8');

        $riskTerms = [
            'کفی طبی',
            'ضد آب',
            'ضدآب',
            'ضدلغزش',
            'ضد لغزش',
            'ارگونوم',
            'e v a',
            'eva',
            'چرم',
            'تهویه',
            'تنفس',
            'قابل شستشو',
            'قابل‌شستشو',
            'ضربه‌گیر',
            'انعطاف',
            'سبک',
            'دوام',
            'بادوام'
        ];

        $presentRiskTerms = [];

        foreach ($riskTerms as $term) {
            if (mb_strpos($lowerAnswer, mb_strtolower($term, 'UTF-8')) !== false) {
                $presentRiskTerms[] = $term;
            }
        }

        echo '<h2>11. Automatic Claim-Risk Scan</h2>';

        if (empty($presentRiskTerms)) {
            echo '<p class="ok">✓ No predefined technical-risk terms were detected.</p>';
        } else {
            echo '<p class="warn">⚠ These terms appeared in the output and must be checked against the verified facts:</p>';
            renderJson($presentRiskTerms);
        }

        echo '<h2>12. Total Test Time</h2>';
        echo '<p><strong>' . number_format(microtime(true) - $testStartedAt, 4) . ' sec</strong></p>';
    }

    echo '<hr>';
    echo '<p class="warn"><strong>Security:</strong> This diagnostic endpoint can trigger billable Atria requests. Delete or restrict it after testing.</p>';


} catch (Throwable $e) {
    http_response_code(500);

    echo '<h2 class="err">Test Error</h2>';
    echo '<p class="err"><strong>' . h($e->getMessage()) . '</strong></p>';
    echo '<h3>Trace</h3>';
    renderPre($e->getTraceAsString());
}

echo '</body></html>';
