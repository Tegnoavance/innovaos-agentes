<?php
declare(strict_types=1);
namespace App\Services;
final class BusinessCrmAdapter extends JsonCrmAdapter {
    public function source(): string { return 'business_crm'; }
}
