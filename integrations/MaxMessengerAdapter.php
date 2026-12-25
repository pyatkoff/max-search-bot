<?php
require_once __DIR__ . '/../contracts/OutboundMetadataMessengerInterface.php';
require_once __DIR__ . '/../services/ConversationRecorder.php';
require_once __DIR__ . '/../services/MaxTransport.php';

class MaxMessengerAdapter implements OutboundMetadataMessengerInterface
{
    private $send;
    private $sendWithButtons;
    private $sendMedia;
    private $editText;
    private $senderType;
    private $recordOutbound;
    private $lastExternalMessageId = '';

    public function __construct(?callable $send = null, ?callable $sendWithButtons = null, string $senderType = 'ai', ?callable $sendMedia = null, bool $recordOutbound = true, ?callable $editText = null)
    {
        $this->send = $send ?: static function ($chatId, string $text) {
            return class_exists('MaxSearchApi') ? MaxSearchApi::MaxSend($text, $chatId) : false;
        };
        $this->sendWithButtons = $sendWithButtons ?: static function ($chatId, string $text, array $buttons): bool {
            return class_exists('MaxSearchApi') && (bool)MaxSearchApi::MaxSendWithButtons($text, $chatId, $buttons);
        };
        $this->sendMedia = $sendMedia ?: static function ($chatId, string $type, string $filePath, string $fileName, string $mimeType, string $text) {
            if (!class_exists('MaxSearchApi') || !defined('MAX_SEARCH_TOKEN')) return false;
            return MaxTransport::uploadAndSend(MaxSearchApi::$TV_API_URL, MAX_SEARCH_TOKEN, $chatId, $type, $filePath, $fileName, $mimeType, $text, dirname(__DIR__) . '/tmp_max_search.txt');
        };
        $this->editText = $editText ?: static function (string $messageId, string $text): bool {
            if (!class_exists('MaxSearchApi') || !defined('MAX_SEARCH_TOKEN')) return false;
            return MaxTransport::editMessage(MaxSearchApi::$TV_API_URL, MAX_SEARCH_TOKEN, $messageId, $text, dirname(__DIR__).'/tmp_max_search.txt');
        };
        $this->senderType = in_array($senderType, ['ai','manager','system'], true) ? $senderType : 'ai';
        $this->recordOutbound = $recordOutbound;
    }

    public function sendSystem($chatId, string $text): bool
    {
        $system = clone $this;
        $system->senderType = 'system';
        return $system->send($chatId, $text);
    }

    public function send($chatId, string $text): bool
    {
        $result = call_user_func($this->send, $chatId, $text);
        $this->lastExternalMessageId = is_string($result) ? trim($result) : '';
        $ok = (bool)$result;
        if ($ok && $this->recordOutbound) ConversationRecorder::outbound('max', $chatId, $text, $this->senderType);
        return $ok;
    }

    public function sendWithButtons($chatId, string $text, array $buttons): bool
    {
        return $this->sendWithButtonsAndMetadata($chatId,$text,$buttons,[]);
    }

    public function sendWithButtonsAndMetadata($chatId, string $text, array $buttons, array $metadata): bool
    {
        $result = call_user_func($this->sendWithButtons, $chatId, $text, $buttons);
        $this->lastExternalMessageId = is_string($result) ? trim($result) : '';
        $ok = (bool)$result;
        if ($ok && $this->recordOutbound) ConversationRecorder::outbound('max', $chatId, $text, $this->senderType, array_merge($metadata,['has_buttons'=>true]));
        return $ok;
    }

    public function sendMedia($chatId, string $type, string $filePath, string $fileName, string $mimeType, string $text = '', string $previewUrl = ''): bool
    {
        $result = call_user_func($this->sendMedia, $chatId, $type, $filePath, $fileName, $mimeType, $text);
        $this->lastExternalMessageId = is_array($result) ? trim((string)($result['message_id'] ?? '')) : '';
        if (!$result) return false;
        $preview = trim($text) !== '' ? $text : ConversationRecorder::attachmentPreview([['type'=>$type]]);
        $metadataAttachment = ['type'=>$type,'name'=>$fileName,'mime_type'=>$mimeType];
        if(trim($previewUrl)!=='')$metadataAttachment['url']=trim($previewUrl);
        if (is_array($result) && !empty($result['attachment']['payload']['token'])) $metadataAttachment['token']=(string)$result['attachment']['payload']['token'];
        if ($this->recordOutbound) ConversationRecorder::outbound('max', $chatId, $preview, $this->senderType, ['attachments'=>[$metadataAttachment]]);
        return true;
    }

    public function lastExternalMessageId(): string
    {
        return $this->lastExternalMessageId;
    }

    public function editText($messageId, string $text): bool
    {
        $messageId=trim((string)$messageId);$text=trim($text);
        if($messageId===''||$text==='') return false;
        return (bool)call_user_func($this->editText,$messageId,$text);
    }

    public function sendContactRequest($chatId, string $text, string $manualCallback, string $backCallback): bool
    {
        $buttons = [
            [['text'=>'📱 Отправить мой номер','request_contact'=>true]],
            [['text'=>'⌨️ Ввести номер вручную','callback_data'=>$manualCallback]],
            [['text'=>'← Назад','callback_data'=>$backCallback]],
        ];
        return $this->sendWithButtons($chatId, $text, $buttons);
    }
}
