<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Document;
use App\Models\DocumentTemplate;
use App\Models\DocumentType;
use App\Models\GeneratedFile;
use App\Models\Quotation;
use App\Models\User;
use App\Services\DocumentTemplates\DocumentTemplateHtmlSanitizer;
use App\Services\Quotations\QuotationPdfPageInspector;
use App\Services\Quotations\QuotationPdfRenderer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuotationPdfAdaptiveLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_document_html_supports_default_a4_and_compact_f4_profiles(): void
    {
        $quotation = $this->createCompleteQuotation($this->buildTableHtml(3), '<p>Terms</p>');
        $renderer = app(QuotationPdfRenderer::class);

        $a4Html = $renderer->documentHtml($quotation);
        $this->assertStringContainsString('@page { size: A4 portrait; margin: 17mm 18mm 16mm; }', $a4Html);
        $this->assertStringContainsString('data-layout-profile="a4"', $a4Html);
        $this->assertStringNotContainsString('size: 215mm 330mm', $a4Html);

        $compactF4Html = $renderer->documentHtml($quotation, QuotationPdfRenderer::LAYOUT_F4_COMPACT);
        $this->assertStringContainsString('@page { size: 215mm 330mm; margin: 12mm 14mm 12mm; }', $compactF4Html);
        $this->assertStringContainsString('data-layout-profile="compact_f4"', $compactF4Html);

        $minimalF4Html = $renderer->documentHtml($quotation, QuotationPdfRenderer::LAYOUT_F4_MINIMAL);
        $this->assertStringContainsString('@page { size: 215mm 330mm; margin: 10mm 12mm 10mm; }', $minimalF4Html);
        $this->assertStringContainsString('data-layout-profile="compact_f4_minimal"', $minimalF4Html);
    }

    public function test_real_chrome_keeps_single_page_quotation_on_default_a4(): void
    {
        $this->skipIfChromeUnavailable();

        $pdf = $this->renderPdfWithRealChrome($this->buildTableHtml(4), '<p>Standard terms.</p>');

        $this->assertSame(1, (new QuotationPdfPageInspector)->pageCount($pdf));
        $this->assertPdfPaperSize($pdf, expectedWidthPt: 595, expectedHeightPt: 842);
    }

    public function test_real_chrome_compacts_two_page_quotation_with_signature_on_page_two_into_single_page_f4(): void
    {
        $this->skipIfChromeUnavailable();

        // Enough rows so default A4 spills signature onto page 2, but compact F4 fits on 1 page.
        $pdf = $this->renderPdfWithRealChrome($this->buildTableHtml(26), '<p>Harga belum termasuk PPN 11%.</p><p>Pembayaran 14 hari setelah invoice diterima.</p>');

        $this->assertSame(1, (new QuotationPdfPageInspector)->pageCount($pdf));
        // F4 = 215mm x 330mm => ~609.45pt x 935.43pt
        $this->assertPdfPaperSize($pdf, expectedWidthPt: 609, expectedHeightPt: 935);
    }

    public function test_real_chrome_reverts_to_default_a4_when_compact_f4_still_produces_two_pages(): void
    {
        $this->skipIfChromeUnavailable();

        // Long enough to stay 2 pages on A4 (with signature on page 2) AND still require 2 pages even on minimal F4.
        $terms = '<ol>'.implode('', array_map(
            fn (int $i): string => "<li>Syarat dan ketentuan layanan nomor {$i}: pelanggan wajib mematuhi jadwal operasional gudang dan ketentuan administrasi sesuai perjanjian kerja sama yang berlaku.</li>",
            range(1, 10),
        )).'</ol>';
        $pdf = $this->renderPdfWithRealChrome($this->buildTableHtml(44), $terms);

        $this->assertSame(2, (new QuotationPdfPageInspector)->pageCount($pdf));
        $this->assertPdfPaperSize($pdf, expectedWidthPt: 595, expectedHeightPt: 842);
    }

    public function test_real_chrome_keeps_a4_when_two_pages_have_signature_on_first_page(): void
    {
        $this->skipIfChromeUnavailable();

        $templateHtml = <<<'HTML'
<p>{{ company_display_name }}</p>
<p>{{ quotation_number }} | {{ quotation_date }}</p>
<p>{{ customer_name }} - {{ customer_address }}</p>
<p>{{ sender_name }} - {{ sender_title }}</p>
<p>{{ subject }}</p>
<p>{{ intro_text }}</p>
<div>{{ quotation_items }}</div>
<p>{{ closing_text }}</p>
<div>{{ signature_block }}</div>
<div class="page-break"></div>
<div>{{ quotation_terms }}</div>
HTML;

        $pdf = $this->renderPdfWithRealChrome(
            $this->buildTableHtml(3),
            '<p>Lampiran syarat dan ketentuan pada halaman kedua.</p>',
            $templateHtml,
        );

        $this->assertSame(2, (new QuotationPdfPageInspector)->pageCount($pdf));
        $this->assertPdfPaperSize($pdf, expectedWidthPt: 595, expectedHeightPt: 842);
    }

    private function renderPdfWithRealChrome(string $itemsHtml, string $termsHtml, ?string $customTemplateHtml = null): string
    {
        $proofRoot = storage_path('framework/testing/disks/pdf-adaptive-proof-'.uniqid());
        config(['filesystems.disks.pdf-adaptive-proof' => [
            'driver' => 'local', 'root' => $proofRoot, 'serve' => false, 'throw' => true,
        ]]);

        $quotation = $this->createCompleteQuotation($itemsHtml, $termsHtml, $customTemplateHtml);
        $file = GeneratedFile::query()->create([
            'owner_type' => $quotation->getMorphClass(),
            'owner_id' => $quotation->getKey(),
            'template_id' => $quotation->template_id,
            'kind' => 'quotation_pdf',
            'status' => 'queued',
            'disk' => 'pdf-adaptive-proof',
            'path' => 'quotation.pdf',
            'mime_type' => 'application/pdf',
            'queued_at' => now('UTC'),
            'generated_by' => $quotation->created_by,
        ]);

        try {
            app(QuotationPdfRenderer::class)->render($file->refresh());

            return Storage::disk('pdf-adaptive-proof')->get($file->path);
        } finally {
            File::deleteDirectory($proofRoot);
        }
    }

    private function createCompleteQuotation(string $itemsHtml, string $termsHtml, ?string $customTemplateHtml = null): Quotation
    {
        $sanitizer = app(DocumentTemplateHtmlSanitizer::class);
        $maker = User::factory()->create();
        $type = DocumentType::query()->firstOrCreate(['code' => 'QUOTATION'], [
            'name' => 'Quotation',
            'number_pattern' => 'QT-JBLU-{YYYY}{MM}{SEQ:4}',
            'approval_mode' => 'direct',
        ]);
        $profile = CompanyProfile::query()->firstOrCreate(['company_code' => 'JBLU'], [
            'legal_name' => 'PT JBLU Logistics',
            'display_name' => 'JBLU',
            'address_lines' => ['Jl. Raya Cakung Cilincing No. 1', 'Jakarta Utara'],
            'city' => 'Jakarta Utara',
            'postal_code' => '14140',
            'country' => 'ID',
            'phone' => '+62 21 555-0100',
            'email' => 'sales@jblu.co.id',
        ]);

        $templateHtml = $sanitizer->sanitize($customTemplateHtml ?? <<<'HTML'
<table style="width: 100%; border-collapse: collapse">
<tbody><tr><td><h2>{{ company_legal_name }}</h2><p>{{ company_address }}</p><p>{{ company_email }} | {{ company_phone }}</p></td><td style="text-align: right"><div>{{ company_logo }}</div></td></tr></tbody>
</table>
<hr>
<table style="width: 100%; border-collapse: collapse">
<tbody>
<tr><td><strong>No.:</strong> {{ quotation_number }}</td><td><strong>Date:</strong> {{ quotation_date }}</td></tr>
<tr><td><strong>To:</strong> {{ customer_name }}</td><td><strong>From:</strong> {{ sender_name }}</td></tr>
<tr><td><strong>Address:</strong> {{ customer_address }}</td><td><strong>Subject:</strong> {{ subject }}</td></tr>
</tbody>
</table>
<p>{{ intro_text }}</p>
<div>{{ quotation_items }}</div>
<div>{{ quotation_terms }}</div>
<p>{{ closing_text }}</p>
<div>{{ signature_block }}</div>
HTML);

        $template = DocumentTemplate::query()->create([
            'company_profile_id' => $profile->getKey(),
            'document_type_id' => $type->getKey(),
            'type' => 'quotation',
            'version' => DocumentTemplate::query()->count() + 1,
            'name' => 'Adaptive Layout Quotation Template',
            'content_html' => $templateHtml,
        ]);

        $sanitizedItems = $sanitizer->sanitize($itemsHtml);
        $sanitizedTerms = $sanitizer->sanitize($termsHtml);

        $quotation = Quotation::query()->create([
            'template_id' => $template->getKey(),
            'quotation_date' => '2026-07-18',
            'subject' => 'Penawaran Harga Layanan Gudang',
            'customer_name' => 'PT Customer Nusantara',
            'customer_address' => 'Jl. Industri Raya No. 88, Bekasi',
            'attention_name' => 'Budi Santoso',
            'attention_role' => 'Procurement Manager',
            'sender_id' => $maker->getKey(),
            'sender_name' => 'Sales JBLU',
            'sender_title' => 'Sales Manager',
            'currency' => 'IDR',
            'intro_text' => 'Dengan hormat, bersama ini kami sampaikan penawaran harga layanan pergudangan.',
            'closing_text' => 'Demikian penawaran ini kami sampaikan, atas perhatian dan kerja samanya kami ucapkan terima kasih.',
            'content_html' => $sanitizedItems,
            'content_sha256' => hash('sha256', $sanitizedItems),
            'terms_html' => $sanitizedTerms,
            'terms_sha256' => hash('sha256', $sanitizedTerms),
            'template_snapshot' => $template->snapshot(),
            'template_content_sha256' => hash('sha256', $templateHtml),
            'status' => 'draft',
            'approval_mode' => 'direct',
            'created_by' => $maker->getKey(),
        ]);

        $seq = Document::query()->count() + 1;
        $document = Document::query()->create([
            'document_type_id' => $type->getKey(),
            'period_year' => 2026,
            'sequence_value' => $seq,
            'number' => sprintf('QT-JBLU-202607%04d', $seq),
            'issued_at' => now('UTC'),
            'issued_by' => $maker->getKey(),
            'title' => $quotation->subject,
            'purpose' => 'Adaptive PDF layout test',
            'source_type' => $quotation->getMorphClass(),
            'source_id' => $quotation->getKey(),
        ]);

        $quotation->update([
            'document_id' => $document->getKey(),
            'status' => 'complete',
            'completed_at' => now('UTC'),
            'completed_by' => $maker->getKey(),
        ]);

        return $quotation->refresh();
    }

    private function buildTableHtml(int $rows): string
    {
        $body = [];
        for ($i = 1; $i <= $rows; $i++) {
            $body[] = "<tr><td>{$i}</td><td>Layanan Storage &amp; Handling Pallet Item {$i}</td><td>Rp 125.000</td><td>Pallet / Hari</td></tr>";
        }

        return '<table border="1" style="width: 100%; border-collapse: collapse"><thead><tr><th>No</th><th>Deskripsi Layanan</th><th>Tarif</th><th>Satuan</th></tr></thead><tbody>'.implode('', $body).'</tbody></table>';
    }

    private function assertPdfPaperSize(string $pdfContents, int $expectedWidthPt, int $expectedHeightPt): void
    {
        $this->assertSame(1, preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([0-9.]+)\s+([0-9.]+)\s*\]/', $pdfContents, $match));
        $this->assertEqualsWithDelta($expectedWidthPt, (float) $match[1], 3.0, 'PDF width does not match expected paper size.');
        $this->assertEqualsWithDelta($expectedHeightPt, (float) $match[2], 3.0, 'PDF height does not match expected paper size.');
    }

    private function skipIfChromeUnavailable(): void
    {
        $candidates = array_filter([
            config('office.pdf.chrome_binary'),
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            '/usr/bin/google-chrome',
            '/usr/bin/chromium',
            '/usr/bin/chromium-browser',
        ]);

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && File::exists($candidate)) {
                return;
            }
        }

        $this->markTestSkipped('Chrome binary tidak tersedia di environment ini.');
    }
}
