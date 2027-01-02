<?php
defined('BASEPATH') || exit('No direct script access allowed');

class SimpleXml
{
    private $invoice;
    private $items;
    private $filename;
    private $options;

    public function __construct(array $params)
    {
        $this->invoice  = $params['invoice'];
        $this->items    = $params['items'];
        $this->filename = $params['filename'];
        $this->options  = $params['options'] ?? [];
    }

    public function xml(): string
    {
        // Create a minimal valid XML for testing
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">' . "\n";
        $xml .= '  <cbc:ID>' . htmlspecialchars((string) $this->invoice->invoice_number) . '</cbc:ID>' . "\n";
        $xml .= '  <cbc:IssueDate>' . htmlspecialchars((string) $this->invoice->invoice_date_created) . '</cbc:IssueDate>' . "\n";
        $xml .= '  <cac:AccountingSupplierParty>' . "\n";
        $xml .= '    <cac:Party>' . "\n";
        $xml .= '      <cac:PartyName><cbc:Name>' . htmlspecialchars((string) $this->invoice->user_company) . '</cbc:Name></cac:PartyName>' . "\n";
        $xml .= '    </cac:Party>' . "\n";
        $xml .= '  </cac:AccountingSupplierParty>' . "\n";
        $xml .= '  <cac:AccountingCustomerParty>' . "\n";
        $xml .= '    <cac:Party>' . "\n";
        $xml .= '      <cac:PartyName><cbc:Name>' . htmlspecialchars((string) $this->invoice->client_name) . '</cbc:Name></cac:PartyName>' . "\n";
        $xml .= '    </cac:Party>' . "\n";
        $xml .= '  </cac:AccountingCustomerParty>' . "\n";
        
        // Add invoice lines
        foreach ($this->items as $item) {
            $xml .= '  <cac:InvoiceLine>' . "\n";
            $xml .= '    <cbc:ID>' . htmlspecialchars((string) $item->item_id) . '</cbc:ID>' . "\n";
            $xml .= '    <cbc:InvoicedQuantity>' . htmlspecialchars((string) $item->item_quantity) . '</cbc:InvoicedQuantity>' . "\n";
            $xml .= '    <cbc:LineExtensionAmount>' . htmlspecialchars((string) $item->item_price) . '</cbc:LineExtensionAmount>' . "\n";
            $xml .= '    <cac:Item><cbc:Name>' . htmlspecialchars((string) $item->item_name) . '</cbc:Name></cac:Item>' . "\n";
            $xml .= '  </cac:InvoiceLine>' . "\n";
        }
        
        $xml .= '  <cac:LegalMonetaryTotal>' . "\n";
        $xml .= '    <cbc:LineExtensionAmount>' . htmlspecialchars((string) $this->invoice->invoice_item_subtotal) . '</cbc:LineExtensionAmount>' . "\n";
        $xml .= '    <cbc:TaxExclusiveAmount>' . htmlspecialchars((string) $this->invoice->invoice_item_subtotal) . '</cbc:TaxExclusiveAmount>' . "\n";
        $xml .= '    <cbc:TaxInclusiveAmount>' . htmlspecialchars((string) $this->invoice->invoice_total) . '</cbc:TaxInclusiveAmount>' . "\n";
        $xml .= '    <cbc:PayableAmount>' . htmlspecialchars((string) $this->invoice->invoice_total) . '</cbc:PayableAmount>' . "\n";
        $xml .= '  </cac:LegalMonetaryTotal>' . "\n";
        $xml .= '</Invoice>' . "\n";

        // Write to file
        $filePath = UPLOADS_TEMP_FOLDER . $this->filename . '.xml';
        file_put_contents($filePath, $xml);

        return $filePath;
    }
}
