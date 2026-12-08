<?php

namespace App\Services\Quotations;

use App\Models\GeneratedFile;
use App\Models\Quotation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

class QuotationPdfRenderer
{
    public const LAYOUT_A4_DEFAULT = 'a4';

    public const LAYOUT_F4_COMPACT = 'compact_f4';

    public const LAYOUT_F4_MINIMAL = 'compact_f4_minimal';

    public function __construct(
        private readonly QuotationDocumentRenderer $documentRenderer,
        private readonly QuotationPdfPageInspector $pageInspector = new QuotationPdfPageInspector,
    ) {}

    public function render(GeneratedFile $file): void
    {
        $quotation = Quotation::query()->with([
            'document', 'template.companyProfile', 'terms',
        ])->findOrFail($file->owner_id);

        if ($file->owner_type !== $quotation->getMorphClass() || $quotation->status !== 'complete' || $quotation->document_id === null) {
            throw new RuntimeException('PDF resmi hanya dapat dibuat dari snapshot quotation complete yang telah bernomor.');
        }

        $renderedContent = $this->documentRenderer->content($quotation, false);
        $defaultHtml = $this->renderDocumentShell($quotation, $renderedContent, self::LAYOUT_A4_DEFAULT);

        $temporaryDirectory = storage_path('app/private/tmp/pdf-'.Str::uuid());
        File::ensureDirectoryExists($temporaryDirectory);

        try {
            $defaultPdfContents = $this->printHtmlToPdf($defaultHtml, $temporaryDirectory, self::LAYOUT_A4_DEFAULT);
            $contents = $defaultPdfContents;

            if (
                $this->pageInspector->pageCount($defaultPdfContents) === 2
                && $this->isSignatureOnSecondPage($defaultHtml, $temporaryDirectory)
            ) {
                foreach ([self::LAYOUT_F4_COMPACT, self::LAYOUT_F4_MINIMAL] as $profile) {
                    $candidateHtml = $this->renderDocumentShell($quotation, $renderedContent, $profile);
                    $candidatePdfContents = $this->printHtmlToPdf($candidateHtml, $temporaryDirectory, $profile);

                    if ($this->pageInspector->pageCount($candidatePdfContents) === 1) {
                        $contents = $candidatePdfContents;

                        break;
                    }
                }
            }

            $disk = Storage::disk($file->disk);
            $temporaryPath = $file->path.'.tmp-'.Str::uuid();
            $disk->put($temporaryPath, $contents);
            if ($disk->exists($file->path)) {
                $disk->delete($file->path);
            }
            $disk->move($temporaryPath, $file->path);

            $file->update([
                'status' => 'ready', 'mime_type' => 'application/pdf', 'size' => strlen($contents),
                'sha256' => hash('sha256', $contents), 'last_error' => null, 'generated_at' => now('UTC'),
            ]);
        } finally {
            File::deleteDirectory($temporaryDirectory);
        }
    }

    public function documentHtml(Quotation $quotation, string $layoutProfile = self::LAYOUT_A4_DEFAULT): string
    {
        return $this->renderDocumentShell(
            $quotation,
            $this->documentRenderer->content($quotation, false),
            $layoutProfile,
        );
    }

    private function renderDocumentShell(Quotation $quotation, string $renderedHtml, string $layoutProfile): string
    {
        return view('quotations.document', [
            'quotation' => $quotation,
            'renderedHtml' => $renderedHtml,
            'isDraft' => false,
            'browserPreview' => false,
            'layoutProfile' => $layoutProfile,
        ])->render();
    }

    private function isSignatureOnSecondPage(string $defaultHtml, string $temporaryDirectory): bool
    {
        $probedHtml = $this->pageInspector->injectSignatureProbe($defaultHtml);
        if ($probedHtml === null) {
            return false;
        }

        $probedPdfContents = $this->printHtmlToPdf($probedHtml, $temporaryDirectory, 'a4-signature-probe');

        return $this->pageInspector->markerPageNumber($probedPdfContents) === 2;
    }

    private function printHtmlToPdf(string $html, string $temporaryDirectory, string $variant): string
    {
        $htmlPath = $temporaryDirectory.DIRECTORY_SEPARATOR."quotation-{$variant}.html";
        $pdfPath = $temporaryDirectory.DIRECTORY_SEPARATOR."quotation-{$variant}.pdf";
        $profilePath = $temporaryDirectory.DIRECTORY_SEPARATOR."chrome-profile-{$variant}";

        File::put($htmlPath, $html);

        $process = new Process([
            $this->chromeBinary(), '--headless=new', '--disable-gpu', '--no-sandbox',
            '--disable-dev-shm-usage', '--no-pdf-header-footer', '--user-data-dir='.$profilePath,
            '--print-to-pdf='.$pdfPath,
            'file:///'.str_replace('\\', '/', $htmlPath),
        ]);
        $process->setTimeout((float) config('office.pdf.timeout_seconds', 120));
        $process->mustRun();

        if (! File::exists($pdfPath) || File::size($pdfPath) === 0) {
            throw new RuntimeException('Chrome tidak menghasilkan file PDF yang valid.');
        }

        return File::get($pdfPath);
    }

    private function chromeBinary(): string
    {
        $configured = config('office.pdf.chrome_binary');
        $candidates = array_filter([
            is_string($configured) ? $configured : null,
            'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
            'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
            '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
        ]);

        foreach ($candidates as $candidate) {
            if (File::exists($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException('Chrome binary tidak ditemukan. Isi OFFICE_CHROME_BINARY dengan path executable Chrome/Chromium.');
    }
}
