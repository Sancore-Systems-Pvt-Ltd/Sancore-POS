<?php

namespace App\Domain\Identity\Enums;

enum RoleCode: string
{
    case Administrator = 'administrator';
    case StoreManager = 'store_manager';
    case Cashier = 'cashier';
    case Auditor = 'auditor';
    case ProtectedDataExporter = 'protected_data_exporter';
}
