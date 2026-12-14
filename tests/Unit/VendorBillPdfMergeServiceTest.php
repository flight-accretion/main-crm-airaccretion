<?php

namespace Tests\Unit;

use App\Services\Operations\VendorBillPdfMergeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

class VendorBillPdfMergeServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function makePdf(
        string $name,
        int $pages = 1
    ): UploadedFile {
        $pdf = new \FPDF();

        for ($page = 1; $page <= $pages; $page++) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', '', 12);
            $pdf->Cell(0, 10, $name . ' Page ' . $page);
        }

        return UploadedFile::fake()->createWithContent(
            $name,
            $pdf->Output('S')
        );
    }

    private function assertPdfPages(
        string $path,
        int $expected
    ): void {
        Storage::disk('local')->assertExists($path);

        $pdf = new Fpdi();

        $this->assertSame(
            $expected,
            $pdf->setSourceFile(
                Storage::disk('local')->path($path)
            )
        );

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles('vendor-bills')
        );
    }

    public function test_single_pdf_is_saved(): void
    {
        $path = app(VendorBillPdfMergeService::class)
            ->merge([
                $this->makePdf('bill.pdf', 2),
            ]);

        $this->assertPdfPages($path, 2);
    }

    public function test_multiple_pdfs_are_merged(): void
    {
        $path = app(VendorBillPdfMergeService::class)
            ->merge([
                $this->makePdf('first.pdf', 2),
                $this->makePdf('second.pdf', 3),
                $this->makePdf('third.pdf', 4),
            ]);

        $this->assertPdfPages($path, 9);
    }

    public function test_single_image_becomes_pdf(): void
    {
        $path = app(VendorBillPdfMergeService::class)
            ->merge([
                UploadedFile::fake()->image(
                    'bill.jpg',
                    800,
                    1200
                ),
            ]);

        $this->assertPdfPages($path, 1);
    }

    public function test_pdf_and_images_are_merged(): void
    {
        $path = app(VendorBillPdfMergeService::class)
            ->merge([
                $this->makePdf('first.pdf', 2),
                UploadedFile::fake()->image('bill.jpg'),
                UploadedFile::fake()->image('bill.png'),
                $this->makePdf('last.pdf', 3),
            ]);

        $this->assertPdfPages($path, 7);
    }

    public function test_ten_files_are_accepted(): void
    {
        $files = [];

        for ($i = 1; $i <= 10; $i++) {
            $files[] = $this->makePdf("bill-$i.pdf");
        }

        $path = app(VendorBillPdfMergeService::class)
            ->merge($files);

        $this->assertPdfPages($path, 10);
    }

    public function test_eleven_files_are_rejected(): void
    {
        $files = [];

        for ($i = 1; $i <= 11; $i++) {
            $files[] = $this->makePdf("bill-$i.pdf");
        }

        $this->expectException(
            ValidationException::class
        );

        app(VendorBillPdfMergeService::class)
            ->merge($files);
    }

    public function test_empty_upload_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        app(VendorBillPdfMergeService::class)
            ->merge([]);
    }

    public function test_invalid_file_is_rejected(): void
    {
        $this->expectException(
            ValidationException::class
        );

        app(VendorBillPdfMergeService::class)
            ->merge([
                UploadedFile::fake()->createWithContent(
                    'invalid.txt',
                    'Not a vendor bill'
                ),
            ]);
    }

    public function test_corrupted_pdf_leaves_no_file(): void
    {
        try {
            app(VendorBillPdfMergeService::class)
                ->merge([
                    $this->makePdf('valid.pdf'),
                    UploadedFile::fake()->createWithContent(
                        'broken.pdf',
                        "%PDF-1.4\nInvalid PDF content"
                    ),
                ]);

            $this->fail(
                'Corrupted PDF was accepted.'
            );
        } catch (ValidationException $e) {
            $this->assertSame(
                [],
                Storage::disk('local')->allFiles(
                    'vendor-bills'
                )
            );
        }
    }
}