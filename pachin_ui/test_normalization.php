<?php
header('Content-Type: text/html; charset=utf-8');

function normalize_persian_chars($string) {
    if (empty($string)) return $string;
    $replacements = [
        'ی' => 'ي', // Persian Ye to Arabic Yeh
        'ك' => 'ک', 
        '٤' => '۴',
        '٥' => '۵',
        '٦' => '۶',
        'ة' => 'ه'
    ];
    return strtr($string, $replacements);
}

$input = "نیکتا موزیک لواشکی 28"; // ورودی کاملاً فارسی (تایپ شده با کیبورد من)
$output = normalize_persian_chars($input);

echo "Input (Persian): " . $input . "<br>";
echo "Output (Should be Arabic Yeh): " . $output . "<br>";

echo "<hr>";
echo "Hex Input: " . bin2hex($input) . "<br>";
echo "Hex Output: " . bin2hex($output) . "<br>";

// Check if output contains Arabic Yeh (d98a)
if (strpos(bin2hex($output), 'd98a') !== false) {
    echo "<h3 style='color:green'>SUCCESS: Output contains Arabic Yeh.</h3>";
} else {
    echo "<h3 style='color:red'>FAILURE: Output does NOT contain Arabic Yeh.</h3>";
}
?>
