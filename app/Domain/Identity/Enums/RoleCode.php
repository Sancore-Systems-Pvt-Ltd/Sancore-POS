<?php

namespace App\Domain\Identity\Enums;

enum RoleCode: string
{
    case Administrator = 'administrator';
    case StoreManager = 'store_manager';
    case Cashier = 'cashier';
    case Auditor = 'auditor';
    case InventoryOfficer = 'inventory_officer';
    case AccountsOfficer = 'accounts_officer';
    case PurchasingOfficer = 'purchasing_officer';
    case ProtectedDataExporter = 'protected_data_exporter';
}
