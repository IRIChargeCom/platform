<?php

class TelegramService {
    private $relayUrl;
    private $relaySecret;
    private $botToken;
    private $defaultChatId;

    public function __construct() {
        // Load configuration or set defaults
        $this->relayUrl = defined('TELEGRAM_RELAY_URL') ? TELEGRAM_RELAY_URL : '';
        $this->relaySecret = defined('TELEGRAM_RELAY_SECRET') ? TELEGRAM_RELAY_SECRET : '';
        $this->botToken = defined('TELEGRAM_BOT_TOKEN') ? TELEGRAM_BOT_TOKEN : '';
        $this->defaultChatId = defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : '';
    }

    /**
     * Sends a text message via Telegram Relay.
     */
    public function sendMessage($message, $chatId = null, $parseMode = 'HTML') {
        $payload = [
            'method' => 'sendMessage',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'text' => $message,
            'parse_mode' => $parseMode
        ];
        return $this->_sendRequest($payload);
    }

    /**
     * Sends a single photo via Telegram Relay.
     *
     * @param string $photoUrl The URL of the photo to send.
     * @param string $caption Optional caption for the photo.
     * @param string|null $chatId Optional chat ID.
     * @param string $parseMode Optional parse mode for caption.
     * @param array|null $keyboard Optional keyboard (inline_keyboard or reply_keyboard).
     */
    public function sendPhoto($photoUrl, $caption = '', $chatId = null, $parseMode = 'HTML', ?array $keyboard = null) {
        $payload = [
            'method' => 'sendPhoto',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'photo' => $photoUrl,
            'caption' => $caption,
            'parse_mode' => $parseMode
        ];
        
        // Add keyboard if provided
        if ($keyboard) {
            $payload['reply_markup'] = $keyboard;
        }
        
        return $this->_sendRequest($payload);
    }

    /**
     * Sends an album (multiple photos) via Telegram Relay using sendMediaGroup.
     *
     * @param array $photoUrls Array of photo URLs.
     * @param string $caption Optional caption for the FIRST photo in the album.
     * @param string|null $chatId Optional chat ID.
     * @param string $parseMode Optional parse mode for caption.
     */
    public function sendAlbum(array $photoUrls, $caption = '', $chatId = null, $parseMode = 'HTML') {
        if (empty($photoUrls)) {
            return ['success' => false, 'error' => 'Photo URLs array is empty.'];
        }

        $media = [];
        foreach ($photoUrls as $index => $url) {
            $item = [
                'type' => 'photo',
                'media' => $url
            ];
            // Caption is only supported on the first item of the group
            if ($index === 0 && !empty($caption)) {
                $item['caption'] = $caption;
                $item['parse_mode'] = $parseMode;
            }
            $media[] = $item;
        }

        $payload = [
            'method' => 'sendMediaGroup',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'media' => $media // Relay/Telegram expects JSON encoded string or array depending on implementation
        ];
        // Note: In _sendRequest we json_encode the whole payload. 
        // Telegram API expects 'media' to be a JSON-serialized string if sent as form-data, 
        // but since we send JSON body to Relay, Relay will handle it.
        // We will pass array here, and let the Relay script forward it correctly.

        return $this->_sendRequest($payload);
    }

    /**
     * Deletes a message from a chat.
     *
     * @param int $messageId The ID of the message to delete.
     * @param string|null $chatId Optional chat ID.
     * @return array Response from Relay.
     */
    public function deleteMessage($messageId, $chatId = null) {
        $payload = [
            'method' => 'deleteMessage',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'message_id' => $messageId
        ];
        return $this->_sendRequest($payload);
    }

    /**
     * Edits the text of a previously sent message.
     *
     * @param int $messageId The ID of the message to edit.
     * @param string $text The new text.
     * @param string|null $chatId Optional chat ID.
     * @param array|null $keyboard Optional new keyboard.
     * @param string $parseMode Optional parse mode.
     * @return array Response from Relay.
     */
    public function editMessageText($messageId, $text, $chatId = null, ?array $keyboard = null, $parseMode = 'HTML') {
        $payload = [
            'method' => 'editMessageText',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => $parseMode
        ];
        
        // IMPORTANT: Because we use Transparent Relay (which sends raw JSON),
        // we must pass 'reply_markup' as an ARRAY, not a JSON string.
        // json_encode will be applied to the whole payload in _sendRequest.
        if ($keyboard) {
            $payload['reply_markup'] = $keyboard; 
        }
        
        return $this->_sendRequest($payload);
    }

    /**
     * Edits the caption of a previously sent message (photo/video/doc).
     *
     * @param int $messageId The ID of the message to edit.
     * @param string $caption The new caption text.
     * @param string|null $chatId Optional chat ID.
     * @param string $parseMode Optional parse mode.
     * @return array Response from Relay.
     */
    public function editMessageCaption($messageId, $caption, $chatId = null, $parseMode = 'HTML') {
        $payload = [
            'method' => 'editMessageCaption',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'message_id' => $messageId,
            'caption' => $caption,
            'parse_mode' => $parseMode
        ];
        return $this->_sendRequest($payload);
    }

    /**
     * Sends a text message with an inline keyboard.
     *
     * @param string $message The text message.
     * @param array $keyboard The keyboard array structure.
     * @param string|null $chatId Optional chat ID.
     * @param string $parseMode Optional parse mode.
     * @return array Response from Relay.
     */
    public function sendMessageWithKeyboard($message, array $keyboard, $chatId = null, $parseMode = 'HTML') {
        $payload = [
            'method' => 'sendMessage',
            'chat_id' => $chatId ?? $this->defaultChatId,
            'text' => $message,
            'parse_mode' => $parseMode,
            
            // IMPORTANT: Because we use Transparent Relay (which sends raw JSON),
            // we must pass 'reply_markup' as an ARRAY, not a JSON string.
            // json_encode will be applied to the whole payload in _sendRequest.
            'reply_markup' => $keyboard 
        ];
        return $this->_sendRequest($payload);
    }

    /**
     * Helper method to send request to Relay Server (Transparent Mode).
     */
    private function _sendRequest($payload) {
        // Validate configuration
        if (empty($this->relayUrl) || empty($this->botToken)) {
            return ['success' => false, 'error' => 'Telegram configuration is missing.'];
        }

        if (empty($payload['chat_id'])) {
            return ['success' => false, 'error' => 'Chat ID is missing.'];
        }

        // Extract Method and Remove from Payload
        $method = $payload['method'] ?? 'sendMessage';
        unset($payload['method']);

        // Init cURL
        $ch = curl_init($this->relayUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload)); // Send pure JSON object
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'X-RELAY-SECRET: ' . $this->relaySecret,
            'X-Bot-Token: ' . $this->botToken,       // Send Token in Header
            'X-Telegram-Method: ' . $method          // Send Method in Header
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            return ['success' => false, 'error' => 'Curl Error: ' . $error];
        }

        $decodedResponse = json_decode($response, true);
        
        if ($httpCode >= 200 && $httpCode < 300 && isset($decodedResponse['ok']) && $decodedResponse['ok'] === true) {
            return ['success' => true, 'data' => $decodedResponse['result']];
        } else {
            // Extract Telegram error description if available
            $errorMsg = $decodedResponse['description'] ?? 'Telegram API Error';
            
            return [
                'success' => false, 
                'error' => $errorMsg, 
                'http_code' => $httpCode, 
                'response' => $decodedResponse ?? $response
            ];
        }
    }
}