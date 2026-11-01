<?php
header('Content-Type: text/html; charset=utf-8');

function normalize_persian_chars($string) {
    if (empty($string)) return $string;
    $replacements = [
        'ي' => 'ی',
        'ك' => 'ک',
        '٤' => '۴',
        '٥' => '۵',
        '٦' => '۶',
        'ة' => 'ه'
    ];
    return strtr($string, $replacements);
}

$input = "سعيدي 206 کفش مشکي 41"; // ورودی با ی و ک عربی
$output = normalize_persian_chars($input);

echo "Original: " . $input . "<br>";
echo "Normalized: " . $output . "<br>";

// بررسی بایت به بایت
echo "<hr>Hex Original: " . bin2hex($input) . "<br>";
echo "Hex Normalized: " . bin2hex($output) . "<br>";

// مقایسه با ی فارسی
$persian_ye = "ی";
echo "<hr>Persian Ye Hex: " . bin2hex($persian_ye) . "<br>";
?>
