<?php

namespace App\Services;

use App\Models\Payment;
use Phar;
use PharData;
use RuntimeException;
use Throwable;
use XMLWriter;

class PaymentHistorySpreadsheet
{
    private const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const DOCUMENT_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PACKAGE_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';

    /** @param iterable<Payment> $payments */
    public function write(iterable $payments): string
    {
        $sheet = tempnam(sys_get_temp_dir(), 'rentbase-receipts-');
        if ($sheet === false) {
            throw new RuntimeException('Unable to create a temporary receipt export.');
        }
        $archive = $sheet.'.zip';

        try {
            $this->writeSheet($sheet, $payments);
            $zip = new PharData($archive, 0, null, Phar::ZIP);
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', $this->relationship('officeDocument', 'xl/workbook.xml'));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->relationship('worksheet', 'worksheets/sheet1.xml'));
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
                .'<workbook xmlns="'.self::SHEET_NS.'" xmlns:r="'.self::DOCUMENT_REL.'">'
                .'<sheets><sheet name="Lịch sử thu tiền" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
            unset($zip);

            return $archive;
        } catch (Throwable $exception) {
            unset($zip);
            if (is_file($archive)) {
                unlink($archive);
            }
            throw $exception;
        } finally {
            unlink($sheet);
        }
    }

    private function relationship(string $kind, string $target): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<Relationships xmlns="'.self::PACKAGE_REL.'"><Relationship Id="rId1" Type="'
            .self::DOCUMENT_REL.'/'.$kind.'" Target="'.$target.'"/></Relationships>';
    }

    /** @param iterable<Payment> $payments */
    private function writeSheet(string $file, iterable $payments): void
    {
        $xml = new XMLWriter;
        if (! $xml->openUri($file)) {
            throw new RuntimeException('Unable to write the receipt worksheet.');
        }
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNs(null, 'worksheet', self::SHEET_NS);
        $xml->startElement('sheetData');
        $this->row($xml, ['Phiếu thu', 'Hóa đơn', 'Phòng', 'Nhóm thuê', 'Kỳ hóa đơn', 'Thời gian nhận (VN)',
            'Hình thức', 'Người ghi nhận', 'Trạng thái', 'Số tiền (VND)']);

        foreach ($payments as $payment) {
            $invoice = $payment->invoice;
            $this->row($xml, [
                'PT-'.$payment->id, $invoice->invoice_number, $invoice->occupancy->room->room_number,
                $invoice->occupancy->rentalGroup->group_code, $invoice->billing_month->format('Y-m'),
                $payment->paid_at->format('d/m/Y H:i:s'),
                $payment->payment_method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản',
                $payment->recordedBy?->username ?? '',
                $payment->correction === null ? 'Có hiệu lực' : 'Đã hủy ghi nhận',
            ], $payment->amount);
        }
        $xml->endDocument();
        $xml->flush();
    }

    private function row(XMLWriter $xml, array $values, ?string $amount = null): void
    {
        // Keep receipt numbers and text as text. Excel numeric cells retain up to 15 digits.
        $numeric = $amount !== null && preg_match('/^\d{1,13}\.\d{2}$/D', $amount) === 1;
        if ($amount !== null && ! $numeric) {
            $values[] = $amount;
        }
        $xml->startElement('row');
        foreach ($values as $value) {
            $xml->startElement('c');
            $xml->writeAttribute('t', 'inlineStr');
            $xml->startElement('is');
            $xml->startElement('t');
            $xml->writeAttribute('xml:space', 'preserve');
            $xml->writeRaw(htmlspecialchars((string) $value, ENT_XML1 | ENT_DISALLOWED | ENT_SUBSTITUTE));
            $xml->endElement();
            $xml->endElement();
            $xml->endElement();
        }
        if ($numeric) {
            $xml->startElement('c');
            $xml->writeElement('v', $amount);
            $xml->endElement();
        }
        $xml->endElement();
    }
}
