<?php

namespace Tests\Unit;

use App\Services\Operations\VendorBillPdfMergeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

/**
 * VB-02: interlaced / 16-bit PNG and EXIF-oriented JPEG bills. Stored test
 * images are built from the TIFF 6.0 Orientation definitions (0th row / 0th
 * column), independently of the service's GD transforms.
 */
class VendorBillImageNormalizationTest extends TestCase
{
    private const W = 300;
    private const H = 200;

    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /** Upright reference colour at display (row, col): four distinct quadrants. */
    private function referenceColour(int $row, int $col): array
    {
        $top = $row < self::H / 2;
        $left = $col < self::W / 2;

        return $top ? ($left ? [255, 0, 0] : [0, 255, 0]) : ($left ? [0, 0, 255] : [255, 255, 0]);
    }

    /** Display (row, col) of stored pixel (r, c) for EXIF orientation $o; $w/$h are stored dimensions. */
    private function displayPosition(int $o, int $r, int $c, int $w, int $h): array
    {
        return match ($o) {
            1 => [$r, $c],
            2 => [$r, $w - 1 - $c],
            3 => [$h - 1 - $r, $w - 1 - $c],
            4 => [$h - 1 - $r, $c],
            5 => [$c, $r],
            6 => [$c, $h - 1 - $r],
            7 => [$w - 1 - $c, $h - 1 - $r],
            8 => [$w - 1 - $c, $r],
        };
    }

    private function jpegWithOrientation(int $o): string
    {
        [$w, $h] = $o >= 5 ? [self::H, self::W] : [self::W, self::H];
        $image = imagecreatetruecolor($w, $h);
        for ($r = 0; $r < $h; $r++) {
            for ($c = 0; $c < $w; $c++) {
                [$dr, $dc] = $this->displayPosition($o, $r, $c, $w, $h);
                [$red, $green, $blue] = $this->referenceColour($dr, $dc);
                imagesetpixel($image, $c, $r, ($red << 16) | ($green << 8) | $blue);
            }
        }
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = ob_get_clean();
        imagedestroy($image);

        // APP1 Exif, big-endian TIFF, one IFD0 entry: Orientation (0x0112, SHORT, 1) = $o.
        $tiff = "MM\x00\x2A\x00\x00\x00\x08" . pack('n', 1)
            . pack('nnN', 0x0112, 3, 1) . pack('n', $o) . "\x00\x00" . pack('N', 0);
        $payload = "Exif\x00\x00" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        $path = $this->tempPath('jpg');
        file_put_contents($path, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));

        return $path;
    }

    private function tempPath(string $extension): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vbtest-' . bin2hex(random_bytes(6)) . '.' . $extension;
        $this->temp[] = $path;

        return $path;
    }

    private function normalize(string $path, string $mime): array
    {
        $method = new \ReflectionMethod(VendorBillPdfMergeService::class, 'normalizedImagePath');
        $method->setAccessible(true);
        $result = $method->invoke(app(VendorBillPdfMergeService::class), $path, $mime);
        if ($result['temporary']) {
            $this->temp[] = $result['path'];
        }

        return $result;
    }

    private function assertColourNear(array $expected, $image, int $x, int $y, string $case): void
    {
        $rgb = imagecolorat($image, $x, $y);
        $actual = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        foreach ($expected as $i => $value) {
            $this->assertLessThan(40, abs($value - $actual[$i]), "$case at ($x,$y): " . json_encode($actual));
        }
    }

    public function test_every_exif_orientation_is_turned_upright(): void
    {
        foreach (range(1, 8) as $o) {
            $source = $this->jpegWithOrientation($o);
            $before = hash_file('sha256', $source);
            $result = $this->normalize($source, 'image/jpeg');

            $this->assertSame($o !== 1, $result['temporary'], "orientation $o re-encoded only when needed");
            $this->assertSame('JPG', $result['type']);
            $this->assertSame($before, hash_file('sha256', $source), "orientation $o: upload unchanged");

            $image = imagecreatefromjpeg($result['path']);
            $this->assertSame([self::W, self::H], [imagesx($image), imagesy($image)], "orientation $o size");
            $this->assertColourNear([255, 0, 0], $image, 75, 50, "o=$o top-left");
            $this->assertColourNear([0, 255, 0], $image, 225, 50, "o=$o top-right");
            $this->assertColourNear([0, 0, 255], $image, 75, 150, "o=$o bottom-left");
            $this->assertColourNear([255, 255, 0], $image, 225, 150, "o=$o bottom-right");
            imagedestroy($image);
        }
    }

    public function test_rotated_phone_photo_lands_on_a_landscape_page_and_temp_files_are_removed(): void
    {
        $tempBefore = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vbill*') ?: [];
        $path = app(VendorBillPdfMergeService::class)->merge([
            new UploadedFile($this->jpegWithOrientation(6), 'photo.jpg', 'image/jpeg', null, true),
            new UploadedFile($this->jpegWithOrientation(8), 'photo2.jpg', 'image/jpeg', null, true),
        ]);

        $pdf = new Fpdi();
        $this->assertSame(2, $pdf->setSourceFile(Storage::disk('local')->path($path)));
        foreach ([1, 2] as $page) {
            $size = $pdf->getTemplateSize($pdf->importPage($page));
            $this->assertSame('L', $size['orientation'], "page $page follows the upright 300x200 photo");
        }
        unset($pdf); gc_collect_cycles(); // FPDI keeps the source open until destroyed (Windows file locks).
        $this->assertSame($tempBefore, glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vbill*') ?: [], 'no temp files left');
    }

    public function test_interlaced_transparent_and_16_bit_pngs_merge(): void
    {
        $interlaced = imagecreatetruecolor(120, 80);
        imagefill($interlaced, 0, 0, 0xFFFFFF);
        imageinterlace($interlaced, true);
        imagepng($interlaced, $interlacedPath = $this->tempPath('png'));

        $alpha = imagecreatetruecolor(120, 80);
        imagesavealpha($alpha, true);
        imagefill($alpha, 0, 0, imagecolorallocatealpha($alpha, 0, 0, 0, 127));
        imagepng($alpha, $alphaPath = $this->tempPath('png'));

        file_put_contents($deepPath = $this->tempPath('png'), $this->sixteenBitPng(40, 30));

        $this->assertTrue($this->normalize($interlacedPath, 'image/png')['temporary']);
        $this->assertFalse($this->normalize($alphaPath, 'image/png')['temporary'], 'standard PNG is used unchanged');
        $this->assertTrue($this->normalize($deepPath, 'image/png')['temporary']);

        $path = app(VendorBillPdfMergeService::class)->merge([
            new UploadedFile($interlacedPath, 'interlaced.png', 'image/png', null, true),
            new UploadedFile($alphaPath, 'alpha.png', 'image/png', null, true),
            new UploadedFile($deepPath, 'deep.png', 'image/png', null, true),
        ]);
        $reader = new Fpdi();
        $this->assertSame(3, $reader->setSourceFile(Storage::disk('local')->path($path)));
        unset($reader); gc_collect_cycles();
    }

    public function test_invalid_png_header_is_rejected_without_leaving_files(): void
    {
        file_put_contents($bad = $this->tempPath('png'), "\x89PNG\r\n\x1a\nnot-a-real-header-at-all");
        try {
            app(VendorBillPdfMergeService::class)->merge([new UploadedFile($bad, 'bad.png', 'image/png', null, true)]);
            $this->fail('expected rejection');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('bad.png', json_encode($e->errors()));
        }
        $this->assertSame([], Storage::disk('local')->allFiles('vendor-bills'));
    }

    /** Minimal valid RGB PNG with 16 bits per channel (GD cannot write one). */
    private function sixteenBitPng(int $width, int $height): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $raw = '';
        for ($y = 0; $y < $height; $y++) {
            $raw .= "\x00" . str_repeat(pack('nnn', 0xFFFF, 0x8000, 0x0000), $width);
        }

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 16, 2, 0, 0, 0))
            . $chunk('IDAT', gzcompress($raw))
            . $chunk('IEND', '');
    }
}
