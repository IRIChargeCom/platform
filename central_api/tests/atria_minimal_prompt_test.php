<?php
declare(strict_types=1);

/**
 * Temporary Atria minimal-prompt diagnostic.
 *
 * Purpose:
 * - Test Atria with a very small prompt.
 * - Measure DNS, connection, TTFB and total request time.
 * - Compare this with the full product prompt test.
 *
 * Remove or restrict this endpoint after testing.
 */

$isRunRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string)($_POST['action'] ?? '') === 'run';

if ($isRunRequest) {
    header('Content-Type: application/json; charset=UTF-8');
    ob_start();
}

require_once __DIR__ . '/../config/config.php';

$apiKey = defined('ATRIA_API_KEY')
    ? (string) ATRIA_API_KEY
    : '';

$apiUrl = defined('ATRIA_API_URL')
    ? (string) ATRIA_API_URL
    : 'https://api.atria-asi.ai/v1/chat/completions';

$model = defined('ATRIA_MODEL')
    ? (string) ATRIA_MODEL
    : 'Atria-Dawn-Preview';

if ($apiKey === '') {
    $error = 'ATRIA_API_KEY is missing.';

    if ($isRunRequest) {
        ob_end_clean();

        echo json_encode(
            [
                'success' => false,
                'error' => $error,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        exit;
    }

    http_response_code(500);
    echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8');
    exit;
}


/*
 * Very small prompt.
 *
 * The purpose is NOT to test the quality of the product description.
 * The purpose is to test whether Atria responds normally to a tiny request.
 */
$prompt =
    'برای محصول «نیم بوت اسپایدرمن نوجوان» فقط یک جمله کوتاه فارسی بنویس. '
    . 'اطلاعات مجاز: برند بوت شیما، رده سنی نوجوان، EVA، ضد لغزش و قابل شستشو. '
    . 'خروجی فقط متن ساده باشد.';


/*
 * POST = execute Atria request
 */
if ($isRunRequest) {

    $started = microtime(true);

    $payload = [
        'model' => $model,
        'messages' => [
            [
                'role' => 'user',
                'content' => $prompt,
            ],
        ],
    ];

    $jsonPayload = json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    $ch = curl_init($apiUrl);

    curl_setopt_array(
        $ch,
        [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,

            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],

            /*
             * Maximum total request time.
             */
            CURLOPT_TIMEOUT => 120,

            /*
             * Maximum time allowed to establish connection.
             */
            CURLOPT_CONNECTTIMEOUT => 15,
        ]
    );

    $response = curl_exec($ch);

    $errno = curl_errno($ch);
    $curlError = curl_error($ch);

    $info = curl_getinfo($ch);

    curl_close($ch);

    $elapsed = microtime(true) - $started;

    /*
     * Try to decode Atria's JSON response.
     */
    $decoded = null;

    if (is_string($response) && $response !== '') {
        $decoded = json_decode($response, true);
    }

    /*
     * Extract normal OpenAI-compatible response text.
     */
    $generatedText = '';

    if (is_array($decoded)) {
        $generatedText = (string) (
            $decoded['choices'][0]['message']['content']
            ?? ''
        );
    }

    /*
     * Clean all diagnostic HTML from the POST response.
     */
    ob_end_clean();

    $httpStatus = (int) ($info['http_code'] ?? 0);

    $success =
        $errno === 0
        && $httpStatus >= 200
        && $httpStatus < 300;

    echo json_encode(
        [
            'success' => $success,

            'model' => $model,

            'prompt' => $prompt,

            'http_status' => $httpStatus,

            'curl_errno' => $errno,

            'curl_error' => $curlError,

            'timing' => [
                'dns' => $info['namelookup_time'] ?? null,

                'connection' => $info['connect_time'] ?? null,

                'pre_transfer' => $info['pretransfer_time'] ?? null,

                'ttfb' => $info['starttransfer_time'] ?? null,

                'total_curl' => $info['total_time'] ?? null,

                'measured_request' => $elapsed,
            ],

            'response_size_bytes' => strlen(
                (string) $response
            ),

            'generated_text' => $generatedText,

            'raw_atria_response' =>
                $decoded !== null
                    ? $decoded
                    : $response,
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

?>
<!doctype html>

<html lang="fa" dir="rtl">

<head>

    <meta charset="utf-8">

    <title>Atria Minimal Prompt Test</title>

    <style>

        body {
            font-family: Tahoma, Arial, sans-serif;
            max-width: 1000px;
            margin: 30px auto;
            padding: 0 20px;
            line-height: 1.8;
        }

        button {
            padding: 10px 18px;
            font-size: 16px;
            cursor: pointer;
        }

        button:disabled {
            cursor: wait;
            opacity: 0.6;
        }

        pre {
            white-space: pre-wrap;
            background: #f5f5f5;
            padding: 15px;
            border-radius: 8px;
            direction: ltr;
            text-align: left;
            overflow-x: auto;
        }

        #status {
            margin: 15px 0;
            font-weight: bold;
        }

    </style>

</head>

<body>

    <h1>تست حداقلی Atria</h1>

    <p>
        این تست فقط یک Prompt بسیار کوچک را با همان
        Endpoint و Model مربوط به Atria ارسال می‌کند.
    </p>

    <p>
        <strong>Prompt:</strong>
        <?= htmlspecialchars(
            $prompt,
            ENT_QUOTES,
            'UTF-8'
        ) ?>
    </p>

    <button id="run">
        اجرای تست
    </button>

    <div id="status"></div>

    <div id="result"></div>


<script>

const button = document.getElementById('run');

const statusEl = document.getElementById('status');

const resultEl = document.getElementById('result');


button.addEventListener('click', async () => {

    button.disabled = true;

    statusEl.textContent =
        'در حال ارسال درخواست به Atria...';

    resultEl.innerHTML = '';

    const started = performance.now();


    try {

        const response = await fetch(
            location.href,
            {
                method: 'POST',

                headers: {
                    'Content-Type':
                        'application/x-www-form-urlencoded'
                },

                body: 'action=run'
            }
        );


        if (!response.ok) {

            throw new Error(
                'HTTP ' + response.status
            );

        }


        const data = await response.json();


        const browserElapsed =
            (performance.now() - started) / 1000;


        statusEl.textContent =
            'پاسخ دریافت شد؛ زمان مرورگر: '
            + browserElapsed.toFixed(3)
            + ' ثانیه';


        resultEl.innerHTML =
            '<h2>نتیجه</h2>'
            +
            '<pre>'
            +
            escapeHtml(
                JSON.stringify(
                    data,
                    null,
                    2
                )
            )
            +
            '</pre>';


    } catch (error) {

        const browserElapsed =
            (performance.now() - started) / 1000;


        statusEl.textContent =
            'خطا پس از '
            + browserElapsed.toFixed(3)
            + ' ثانیه: '
            + error;


    } finally {

        button.disabled = false;

    }

});


function escapeHtml(value) {

    return String(value)

        .replaceAll('&', '&amp;')

        .replaceAll('<', '&lt;')

        .replaceAll('>', '&gt;')

        .replaceAll('"', '&quot;')

        .replaceAll(
            "'",
            '&#039;'
        );

}

</script>

</body>

</html>