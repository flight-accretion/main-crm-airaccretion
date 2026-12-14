<?php

namespace App\Services\Operations;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use setasign\Fpdi\Fpdi;

class VendorBillPdfMergeService
{
    public const MAX_FILES = 10;

    public const MAX_FILE_BYTES = 10 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 50 * 1024 * 1024;

    public function merge(array $files): string
    {
        $this->validateFiles($files);

        $disk = Storage::disk('local');

        $path = 'vendor-bills/' . Str::uuid() . '.pdf';

        $currentFile = null;

        try {
            $pdf = new Fpdi();

            $pdf->SetAutoPageBreak(false);

            $expectedPages = 0;

            foreach ($files as $file) {
                $currentFile = $file->getClientOriginalName();

                $source = $file->getRealPath();

                $mime = $file->getMimeType();

                if ($mime === 'application/pdf') {
                    $pageCount = $pdf->setSourceFile($source);

                    if ($pageCount < 1) {
                        throw new \RuntimeException(
                            'PDF contains no pages.'
                        );
                    }

                    $expectedPages += $pageCount;

                    for ($page = 1; $page <= $pageCount; $page++) {
                        $template = $pdf->importPage($page);

                        $size = $pdf->getTemplateSize($template);

                        $pdf->AddPage(
                            $size['orientation'],
                            [$size['width'], $size['height']]
                        );

                        $pdf->useTemplate($template);
                    }
                } else {
                    $this->appendImage($pdf, $file);

                    $expectedPages++;
                }
            }

            $currentFile = null;

            $disk->makeDirectory('vendor-bills');

            $pdf->Output('F', $disk->path($path));

            clearstatcache(true, $disk->path($path));

            if (!$disk->exists($path) || $disk->size($path) <= 0) {
                throw new \RuntimeException(
                    'Merged PDF could not be generated.'
                );
            }

            // Verify that the resulting PDF can be opened.
          $verification = new Fpdi();

            $actualPages = $verification->setSourceFile(
                $disk->path($path)
            );

            if ($expectedPages < 1 || $actualPages !== $expectedPages) {
                throw new \RuntimeException(
                    'Merged PDF page count does not match the uploaded bills.'
                );
            }

            return $path;

        } catch (\Throwable $e) {
            if ($disk->exists($path)) {
                $disk->delete($path);
            }

            Log::warning('Vendor bill PDF generation failed.', [
                'exception' => get_class($e),
            ]);

            throw ValidationException::withMessages([
                'vendor_bill' => $currentFile
                    ? 'Could not process bill: ' . $currentFile
                    : 'Could not generate the merged vendor bill PDF.',
            ]);
        }
    }

    private function validateFiles(array $files): void
    {
        if (count($files) < 1 || count($files) > self::MAX_FILES) {
            throw ValidationException::withMessages([
                'vendor_bill' => 'Select between 1 and 10 vendor bills.',
            ]);
        }

        $totalBytes = 0;

        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                throw ValidationException::withMessages([
                    'vendor_bill' => 'An uploaded bill is invalid.',
                ]);
            }

            $size = $file->getSize();

            if (!$size || $size > self::MAX_FILE_BYTES) {
                throw ValidationException::withMessages([
                    'vendor_bill' =>
                        $file->getClientOriginalName()
                        . ' must not exceed 10 MB and cannot be empty.',
                ]);
            }

            if (!in_array($file->getMimeType(), [
                'application/pdf',
                'image/jpeg',
                'image/png',
            ], true)) {
                throw ValidationException::withMessages([
                    'vendor_bill' =>
                        $file->getClientOriginalName()
                        . ' is not a supported bill format.',
                ]);
            }

            $totalBytes += $size;
        }

        if ($totalBytes > self::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages([
                'vendor_bill' =>
                    'Combined vendor bill size must not exceed 50 MB.',
            ]);
        }
    }

    private function appendImage(
        Fpdi $pdf,
        UploadedFile $file
    ): void {
        $original = $file->getRealPath();

        // A normalized copy is written to a temp file only when FPDF cannot
        // place the upload as-is; the uploaded file itself is never changed.
        $normalized = $this->normalizedImagePath(
            $original,
            $file->getMimeType()
        );

        $source = $normalized['path'];

        try {
            $this->placeImage($pdf, $source, $normalized['type']);
        } finally {
            if ($normalized['temporary'] && is_file($source)) {
                @unlink($source);
            }
        }
    }

    private function placeImage(Fpdi $pdf, string $source, string $type): void
    {
        $image = @getimagesize($source);

        if (!$image || $image[0] <= 0 || $image[1] <= 0) {
            throw new \RuntimeException('Invalid image.');
        }

        $orientation = $image[0] > $image[1] ? 'L' : 'P';

        $pdf->AddPage($orientation, 'A4');

        $pageWidth = $pdf->GetPageWidth();

        $pageHeight = $pdf->GetPageHeight();

        $margin = 10;

        $scale = min(
            ($pageWidth - 2 * $margin) / $image[0],
            ($pageHeight - 2 * $margin) / $image[1]
        );

        $width = $image[0] * $scale;

        $height = $image[1] * $scale;

        $pdf->Image(
            $source,
            ($pageWidth - $width) / 2,
            ($pageHeight - $height) / 2,
            $width,
            $height,
            $type
        );
    }

    /**
     * Returns ['path', 'type', 'temporary'] for an image FPDF can embed.
     *
     * - JPEG with an EXIF orientation other than 1 (rotated or mirrored phone
     *   photos) is turned upright and re-encoded at high quality.
     * - PNG that FPDF cannot read (interlaced, or more than 8 bits per
     *   channel) is re-encoded losslessly as a non-interlaced 8-bit PNG,
     *   keeping transparency.
     * - Anything else is used unchanged, with no re-encoding.
     */
    private function normalizedImagePath(string $source, ?string $mime): array
    {
        if ($mime === 'image/png') {
            if (!$this->pngNeedsReencoding($source)) {
                return ['path' => $source, 'type' => 'PNG', 'temporary' => false];
            }

            $image = @imagecreatefrompng($source);

            if (!$image) {
                throw new \RuntimeException('Invalid PNG image.');
            }

            return $this->writeTemporary($image, 'PNG');
        }

        $orientation = $this->exifOrientation($source);

        if ($orientation < 2 || $orientation > 8) {
            return ['path' => $source, 'type' => 'JPG', 'temporary' => false];
        }

        $image = @imagecreatefromjpeg($source);

        if (!$image) {
            throw new \RuntimeException('Invalid JPEG image.');
        }

        return $this->writeTemporary(
            $this->applyExifOrientation($image, $orientation),
            'JPG'
        );
    }

    private function pngNeedsReencoding(string $source): bool
    {
        $handle = @fopen($source, 'rb');

        if (!$handle) {
            throw new \RuntimeException('Unreadable PNG image.');
        }

        // Signature (8) + IHDR length/type (8) + width/height (8), then
        // bit depth, colour type, compression, filter, interlace.
        $header = fread($handle, 29);

        fclose($handle);

        if (strlen($header) < 29 || substr($header, 12, 4) !== 'IHDR') {
            throw new \RuntimeException('Invalid PNG image.');
        }

        return ord($header[28]) !== 0 || ord($header[24]) > 8;
    }

    private function exifOrientation(string $source): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($source, 'IFD0');

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    /**
     * EXIF orientation 2-8 to upright (TIFF 6.0 Orientation tag).
     * imagerotate() angles are anticlockwise.
     */
    private function applyExifOrientation(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip(
                $image,
                $orientation === 2 || $orientation === 7
                    ? IMG_FLIP_HORIZONTAL
                    : IMG_FLIP_VERTICAL
            );
        }

        $angle = [3 => 180, 4 => 0, 5 => 270, 6 => 270, 7 => 270, 8 => 90][$orientation] ?? 0;

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        imagedestroy($image);

        if (!$rotated) {
            throw new \RuntimeException('Image could not be rotated.');
        }

        return $rotated;
    }

    private function writeTemporary(\GdImage $image, string $type): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vbill');

        try {
            if ($path === false) {
                throw new \RuntimeException('Temporary image could not be created.');
            }

            if ($type === 'PNG') {
                imageinterlace($image, false);
                imagealphablending($image, false);
                imagesavealpha($image, true);
                $written = imagepng($image, $path, 6);
            } else {
                $written = imagejpeg($image, $path, 95);
            }

            if (!$written || !is_file($path) || filesize($path) <= 0) {
                throw new \RuntimeException('Temporary image could not be written.');
            }
        } catch (\Throwable $e) {
            if ($path && is_file($path)) {
                @unlink($path);
            }

            throw $e;
        } finally {
            imagedestroy($image);
        }

        return ['path' => $path, 'type' => $type, 'temporary' => true];
    }
}