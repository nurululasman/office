<?php

namespace Tests\Unit\Quotations;

use App\Services\Quotations\QuotationPdfPageInspector;
use PHPUnit\Framework\TestCase;

class QuotationPdfPageInspectorTest extends TestCase
{
    public function test_it_counts_pages_and_locates_signature_marker_on_second_page(): void
    {
        $pdf = <<<'PDF'
%PDF-1.4
10 0 obj
<< /Type /Pages /Kids [2 0 R 6 0 R] /Count 2 >>
endobj
2 0 obj
<< /Type /Page /Parent 10 0 R /MediaBox [0 0 595 842] >>
endobj
6 0 obj
<< /Type /Page /Parent 10 0 R /MediaBox [0 0 595 842] /Annots [8 0 R] >>
endobj
8 0 obj
<< /Type /Annot /Subtype /Link /A << /Type /Action /S /URI /URI (https://office.invalid/#quotation-signature-page-probe) >> >>
endobj
PDF;

        $inspector = new QuotationPdfPageInspector;

        $this->assertSame(2, $inspector->pageCount($pdf));
        $this->assertSame(2, $inspector->markerPageNumber($pdf));
    }

    public function test_it_locates_signature_marker_via_indirect_annots_array_on_first_page(): void
    {
        $pdf = <<<'PDF'
%PDF-1.4
1 0 obj
<< /Type /Pages /Kids [2 0 R 3 0 R] /Count 2 >>
endobj
2 0 obj
<< /Type /Page /Parent 1 0 R /Annots 4 0 R >>
endobj
3 0 obj
<< /Type /Page /Parent 1 0 R >>
endobj
4 0 obj
[5 0 R]
endobj
5 0 obj
<< /Type /Annot /Subtype /Link /A << /S /URI /URI (https://office.invalid/#quotation-signature-page-probe) >> >>
endobj
PDF;

        $inspector = new QuotationPdfPageInspector;

        $this->assertSame(2, $inspector->pageCount($pdf));
        $this->assertSame(1, $inspector->markerPageNumber($pdf));
    }

    public function test_it_injects_signature_probe_only_when_signatures_section_exists(): void
    {
        $inspector = new QuotationPdfPageInspector;

        $withSignature = '<html><head><style></style></head><body><section class="signatures"><div>Sign</div></section></body></html>';
        $probed = $inspector->injectSignatureProbe($withSignature);

        $this->assertNotNull($probed);
        $this->assertStringContainsString(QuotationPdfPageInspector::SIGNATURE_PROBE_URI, $probed);
        $this->assertStringContainsString('.signatures { position: relative !important; }', $probed);

        $withoutSignature = '<html><head></head><body><p>No signature</p></body></html>';
        $this->assertNull($inspector->injectSignatureProbe($withoutSignature));
    }
}
