<?php

namespace App\Shared\Exceptions;

use RuntimeException;

final class BusinessRuleException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $ruleCode = 'business_rule_violation',
    ) {
        parent::__construct($message);
    }
}
