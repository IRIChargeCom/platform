<?php
/**
 * سرویس ارتباط با هوش مصنوعی Gemini
 * با قابلیت جستجو در گوگل (Grounding)
 */

class AIService {
    private $apiKey;
    private $provider;
    private $apiUrl = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro-preview:generateContent';

    public function __construct() {
        // Provider can be selected in config. Gemini remains available as a fallback option.
        $this->provider = defined('AI_PROVIDER') ? strtolower(trim(AI_PROVIDER)) : 'gemini';

        if ($this->provider === 'atria') {
            $this->apiKey = defined('ATRIA_API_KEY') ? ATRIA_API_KEY : '';
        } else {
            $this->provider = 'gemini';
            $this->apiKey = defined('GEMINI_API_KEY') ? GEMINI_API_KEY : '';
        }
    }

    public function generateProductDescription(string $productName, string $brand, string $model, string $category = '', string $gender = '', string $age_group = '', string $tags = ''): string {
        if (empty($this->apiKey)) {
            $providerName = $this->provider === 'atria' ? 'Atria' : 'Gemini';
            throw new Exception("$providerName API Key is missing in config.");
        }

        $searchQuery = trim("$brand $model $category $productName");
        
        // ساخت بخش مشخصات اضافی برای پرامپت
        $specs = "";
        if ($category) $specs .= "- دسته‌بندی: $category\n";
        if ($brand) $specs .= "- برند: $brand\n";
        if ($model) $specs .= "- مدل: $model\n";
        if ($gender) $specs .= "- جنسیت: $gender\n";
        if ($age_group) $specs .= "- رده سنی: $age_group\n";
        if ($tags) $specs .= "- ویژگی‌های کلیدی (تگ‌ها): $tags\n";

        // پرامپت مهندسی شده برای نوشتن توضیحات محصول
        $promptText = "
        نقش: تو یک کپی‌رایتر حرفه‌ای و متخصص سئو برای یک فروشگاه اینترنتی بزرگ کیف و کفش در ایران هستی.
        
        محصول هدف: '$productName'
        مشخصات کلی:
        $specs
        
        وظیفه: 
        1. در اینترنت درباره این محصول (مدل $model از برند $brand) جستجو کن تا اطلاعات فنی دقیق، ویژگی‌های کلیدی و مزایای رقابتی آن را پیدا کنی.
        2. یک توضیحات محصول جذاب، ترغیب‌کننده و کامل به زبان 'فارسی' بنویس.
        
        نکات بسیار مهم (حتما رعایت کن):
        - **لحن:** محترمانه، صمیمی، حرفه‌ای و متناسب با مخاطب (اگر بچه‌گانه است صمیمی‌تر، اگر رسمی است جدی‌تر).
        - **صحت اطلاعات:** حتما از اطلاعات واقعی و به‌روز استفاده کن (از نتایج جستجو). از کلی‌گویی پرهیز کن.
        - **کلی بودن:** این توضیحات برای 'صفحه اصلی محصول' است که شامل رنگ‌بندی و سایزهای مختلف می‌شود. بنابراین **به هیچ وجه** به سایز خاص (مثلا ۴۰) یا رنگ خاص اشاره نکن. متن باید برای تمام واریانت‌ها صدق کند.
        - متن را طوری بنویس که مشتری احساس نیاز کند و ترغیب به خرید شود.

        ساختار پاسخ (حتما از تگ‌های HTML استفاده کن و استایل نده):
        - <h2>عنوان جذاب شامل نام محصول (بدون ذکر رنگ و سایز)</h2>
        - <p>یک مقدمه کوتاه و احساسی که کاربر را جذب کند.</p>
        - <h3>ویژگی‌های برجسته:</h3>
        - <ul>لیست ویژگی‌های فنی و کاربردی (مثل جنس رویه و زیره، کفی طبی، تکنولوژی ساخت، کارایی، مزایا).</ul>
        - <h3>چرا این محصول را بخریم؟</h3>
        - <p>توضیح درباره ارزش خرید، دوام و کیفیت.</p>
        
        خروجی: فقط کد HTML تمیز (بدون تگ ```html).
        ";

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $promptText]
                    ]
                ]
            ]
            // 'tools' => [
            //     [
            //         'google_search_retrieval' => [
            //             'dynamic_retrieval_config' => [
            //                 'mode' => 'MODE_DYNAMIC',
            //                 'dynamic_threshold' => 0.7
            //             ]
            //         ]
            //     ]
            // ]
        ];

        $response = $this->makeRequest($payload);
        return $this->extractText($response);
    }

    private function makeRequest(array $payload): array {
        if ($this->provider === 'atria') {
            return $this->makeAtriaRequest($payload);
        }

        return $this->makeGeminiRequest($payload);
    }

    /**
     * Original Gemini request path.
     * Kept intact so Gemini/Relay remains available when AI_PROVIDER=gemini.
     */
    private function makeGeminiRequest(array $payload): array {
        $headers = [
            'Content-Type: application/json'
        ];

        // 1. Check for Relay Server (Preferred for Iran)
        if (defined('GEMINI_RELAY_URL') && !empty(GEMINI_RELAY_URL)) {
            // Send secret as GET param to avoid header stripping issues
            $relaySecret = defined('GEMINI_RELAY_SECRET') ? GEMINI_RELAY_SECRET : '';
            // Revert to 1.5-flash due to quota limits on 2.0
            $url = GEMINI_RELAY_URL . '?key=' . $this->apiKey . '&secret=' . urlencode($relaySecret) . '&model=gemini-2.5-flash';
        } else {
            // 2. Direct connection (Use Google API URL)
            $url = $this->apiUrl . '?key=' . $this->apiKey;
        }

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        // 3. Apply Proxy if Relay is NOT used and Proxy IS configured
        if ((!defined('GEMINI_RELAY_URL') || empty(GEMINI_RELAY_URL)) && defined('PROXY_ADDRESS') && !empty(PROXY_ADDRESS)) {
            curl_setopt($ch, CURLOPT_PROXY, PROXY_ADDRESS);
            if (defined('PROXY_AUTH') && !empty(PROXY_AUTH)) {
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, PROXY_AUTH);
            }
        }

        // curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Uncomment if needed

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            throw new Exception('Curl error: ' . curl_error($ch));
        }
        curl_close($ch);

        $decoded = json_decode($result, true);

        if ($httpCode >= 400) {
            $errorMsg = $decoded['error']['message'] ?? 'Unknown API Error';
            // Check if it's a relay error
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                $errorMsg = $decoded['error'];
            }
            throw new Exception("Gemini API Error ($httpCode): $errorMsg");
        }

        if ($decoded === null) {
            error_log("AIService: Failed to decode JSON response from Gemini/Relay.");
            return [];
        }

        return $decoded;
    }

    /**
     * Direct Atria Chat Completions request.
     * No Gemini relay/proxy is used on this path.
     */
    private function makeAtriaRequest(array $payload): array {
        if (!defined('ATRIA_API_URL') || empty(ATRIA_API_URL)) {
            throw new Exception("Atria API URL is missing in config.");
        }

        $promptText = $payload['contents'][0]['parts'][0]['text'] ?? '';
        if ($promptText === '') {
            throw new Exception("AI prompt is empty.");
        }

        $atriaPayload = [
            'model' => defined('ATRIA_MODEL') ? ATRIA_MODEL : 'Atria-Dawn-Preview',
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $promptText
                ]
            ]
        ];

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey
        ];

        $ch = curl_init(ATRIA_API_URL);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($atriaPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            throw new Exception('Atria Curl error: ' . curl_error($ch));
        }
        curl_close($ch);

        $decoded = json_decode($result, true);

        if ($httpCode >= 400) {
            $errorMsg = $decoded['error']['message'] ?? 'Unknown Atria API Error';
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                $errorMsg = $decoded['error'];
            }
            throw new Exception("Atria API Error ($httpCode): $errorMsg");
        }

        if ($decoded === null) {
            error_log("AIService: Failed to decode JSON response from Atria.");
            return [];
        }

        return $decoded;
    }
    /**
     * تولید کلمات کلیدی، عنوان و توضیحات متا سئو به صورت هوشمند
     */
    public function generateProductSEOMeta(string $productName, string $brand, string $model, string $category = '', string $gender = '', string $age_group = '', string $tags = ''): array {
        if (empty($this->apiKey)) {
            $providerName = $this->provider === 'atria' ? 'Atria' : 'Gemini';
            throw new Exception("$providerName API Key is missing in config.");
        }

        $specs = "";
        if ($category) $specs .= "- دسته‌بندی: $category\n";
        if ($brand) $specs .= "- برند: $brand\n";
        if ($model) $specs .= "- مدل: $model\n";
        if ($gender) $specs .= "- جنسیت: $gender\n";
        if ($age_group) $specs .= "- رده سنی: $age_group\n";
        if ($tags) $specs .= "- ویژگی‌های کلیدی: $tags\n";

        $promptText = "
        نقش: تو یک متخصص سئو (SEO) حرفه‌ای برای فروشگاه‌های اینترنتی کیف و کفش در ایران هستی.
        
        محصول هدف: '$productName'
        مشخصات:
        $specs
        
        وظیفه: برای این محصول، سه فیلد سئو شامل 'کلمه کلیدی تمرکزی (focus_keyword)'، 'عنوان سئو (seo_title)' و 'توضیحات متای سئو (seo_description)' تولید کن.
        
        قوانین بسیار مهم سئو:
        1. کلمه کلیدی تمرکزی (focus_keyword): باید عبارت اصلی باشد که کاربران در گوگل برای خرید این محصول جستجو می‌کنند. نباید خیلی طولانی باشد (حداکثر ۴ کلمه). مثل: 'خرید دمپایی پاپا امیلی' یا 'دمپایی پاپا مدل امیلی'.
        2. عنوان سئو (seo_title): جذاب و ترغیب‌کننده برای افزایش کلیک (CTR) باشد. کلمه کلیدی در ابتدای آن بیاید. بین ۵۰ تا ۶۰ کاراکتر باشد. مثل: 'دمپایی پاپا مدل امیلی | قیمت و خرید با کفی طبی روفرشی'.
        3. توضیحات متای سئو (seo_description): شامل کلمه کلیدی تمرکزی باشد. ترغیب‌کننده بوده و خلاصه ویژگی‌های محصول (مانند طبی، سبک، ارگونومیک، مناسب بودن برای جنسیت ذکر شده) را در خود جای دهد. طول آن بین ۱۲۰ تا ۱۶۰ کاراکتر باشد.
        
        قالب پاسخ: پاسخ را حتماً و بدون هیچ کاراکتر اضافی در قالب یک شیء JSON با ساختار زیر ارسال کن:
        {
          \"focus_keyword\": \"کلمه کلیدی اینجا\",
          \"seo_title\": \"عنوان سئو اینجا\",
          \"seo_description\": \"توضیحات متا اینجا\"
        }
        
        خروجی: فقط و فقط متن خام JSON بدون تگ‌های ```json یا ```.
        ";

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $promptText]
                    ]
                ]
            ]
        ];

        $response = $this->makeRequest($payload);
        $text = $this->extractText($response);
        
        // Clean markdown code blocks if any
        $text = preg_replace('/```json|```/', '', $text);
        $text = trim($text);
        
        $decoded = json_decode($text, true);
        if (!is_array($decoded) || !isset($decoded['focus_keyword'])) {
            // Fallback
            return [
                'focus_keyword' => trim("$category $brand مدل $model"),
                'seo_title' => "$category $brand مدل $model | خرید آنلاین و قیمت",
                'seo_description' => "خرید آنلاین و قیمت $category $brand مدل $model. محصول با کیفیت عالی، با دوام، سبک و راحت مناسب استفاده روزمره."
            ];
        }

        return $decoded;
    }

    private function extractText(array $response): string {
        if ($this->provider === 'atria') {
            return $response['choices'][0]['message']['content'] ?? '';
        }

        if (isset($response['candidates'][0]['content']['parts'][0]['text'])) {
            return $response['candidates'][0]['content']['parts'][0]['text'];
        }
        return '';
    }
}
?>