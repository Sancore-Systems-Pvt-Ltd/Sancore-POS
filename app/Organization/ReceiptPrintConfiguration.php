<?php

namespace App\Organization;

final class ReceiptPrintConfiguration
{
    public static function hash(object $settings, object $location, object $register): string
    {
        return hash('sha256', json_encode([
            $settings->business_name,
            $settings->document_footer,
            $location->id,
            $location->name,
            $register->code,
            $register->name,
            $register->receipt_header,
            $register->receipt_footer,
        ], JSON_THROW_ON_ERROR));
    }
}
