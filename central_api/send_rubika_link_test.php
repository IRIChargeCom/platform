<?php
require_once 'd:/xampp/htdocs/central_api/config/config.php';
require_once 'd:/xampp/htdocs/central_api/services/MessengerService.php';

$messenger = new MessengerService();

// Let's send a support message to Ali Rubika user
$chatId = 'b0pHAl0h9V06934a3486284c8ccaad7c'; 

$whatsappLink = "https://wa.me/+989365806400";
$messengerLink = "https://rubika.ir/ali_king_thr";

$text = "Test support menu buttons:";

$buttons = [
    [
        ['text' => "💬 پیام در روبیکا", 'url' => $messengerLink],
    ],
    [
        ['text' => '📲 واتس‌اپ', 'url' => $whatsappLink],
    ],
    [
        ['text' => '🏠 بازگشت به منوی اصلی', 'callback_data' => 'main_menu'],
    ]
];

$res = $messenger->sendMessage($text, $chatId, 'rubika', 'HTML', ['inline_keyboard' => $buttons]);

echo "Response from Rubika:\n";
print_r($res);
