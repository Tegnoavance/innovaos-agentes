<?php
declare(strict_types=1);
namespace App\Services;
final class WhatsAppCrmAdapter extends JsonCrmAdapter {
    public function source(): string { return 'whatsapp_crm'; }
}
