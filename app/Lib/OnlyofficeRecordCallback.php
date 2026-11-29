<?php
class OnlyofficeRecordCallback {
    public static function signature($companyId, $fileId, $userId, $mode) {
        $path = APP . 'Config' . DS . 'onlyoffice_record_callback_key.php';
        $secret = getenv('FLINKISO_ONLYOFFICE_RECORD_CALLBACK_KEY');
        if (!$secret && is_readable($path)) $secret = require $path;
        if (!is_string($secret) || strlen($secret) < 64) return null;
        return hash_hmac('sha256', "record-document:$companyId:$fileId:$userId:$mode", $secret);
    }
}
