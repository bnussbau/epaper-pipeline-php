<?php

declare(strict_types=1);

use Bnussbau\EpaperPipeline\EpaperPipeline;
use Bnussbau\EpaperPipeline\Exceptions\ProcessingException;
use Bnussbau\EpaperPipeline\Model;
use Bnussbau\EpaperPipeline\StageInterface;
use Bnussbau\EpaperPipeline\Stages\BrowserStage;
use Bnussbau\EpaperPipeline\Stages\ImageStage;

afterEach(function (): void {
    // Clean up after each test
    EpaperPipeline::restore();
});

it('can enable and disable fake mode', function (): void {
    expect(EpaperPipeline::isFake())->toBeFalse();
    expect(EpaperPipeline::getFakeSeed())->toBeNull();

    EpaperPipeline::fake();
    expect(EpaperPipeline::isFake())->toBeTrue();
    expect(EpaperPipeline::getFakeSeed())->toBeNull();

    EpaperPipeline::fake(seed: 'plugin-1');
    expect(EpaperPipeline::getFakeSeed())->toBe('plugin-1');

    EpaperPipeline::restore();
    expect(EpaperPipeline::isFake())->toBeFalse();
    expect(EpaperPipeline::getFakeSeed())->toBeNull();
});

it('returns mock image path when browser stage is in fake mode', function (): void {
    EpaperPipeline::fake();

    $browserStage = new BrowserStage;
    $browserStage->html('<html><body>Test</body></html>');

    $result = $browserStage(null);

    expect($result)->toBeString();
    expect(file_exists($result))->toBeTrue();
    expect(str_contains($result, 'browsershot_fake_'))->toBeTrue();
    expect(str_ends_with($result, '.png'))->toBeTrue();
});

it('returns mock processed image path when image stage is in fake mode', function (): void {
    EpaperPipeline::fake();

    // Create a temporary input image
    $inputImage = tempnam(sys_get_temp_dir(), 'test_input_').'.png';
    $image = imagecreate(10, 10);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $white);
    imagepng($image, $inputImage);

    $imageStage = new ImageStage;
    $imageStage->format('png')->width(800)->height(480);

    $result = $imageStage($inputImage);

    expect($result)->toBeString();
    expect(file_exists($result))->toBeTrue();
    expect(str_contains($result, '_processed.png'))->toBeTrue();

    // Clean up
    unlink($inputImage);
    unlink($result);
});

it('processes full pipeline in fake mode', function (): void {
    EpaperPipeline::fake();

    $html = '<html><body>Test Content</body></html>';

    $result = (new EpaperPipeline)
        ->model(Model::OG)
        ->pipe((new BrowserStage)->html($html))
        ->pipe(new ImageStage)
        ->process();

    expect($result)->toBeString();
    expect(file_exists($result))->toBeTrue();
    expect(str_contains((string) $result, '_processed.png'))->toBeTrue();

    // Clean up
    unlink($result);
});

it('respects image stage configuration in fake mode', function (): void {
    EpaperPipeline::fake();

    // Create a temporary input image
    $inputImage = tempnam(sys_get_temp_dir(), 'test_input_').'.png';
    $image = imagecreate(10, 10);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $white);
    imagepng($image, $inputImage);

    $imageStage = new ImageStage;
    $imageStage
        ->format('bmp')
        ->width(400)
        ->height(300)
        ->outputPath('/tmp/custom_output.bmp');

    $result = $imageStage($inputImage);

    expect($result)->toBe('/tmp/custom_output.bmp');
    expect(file_exists($result))->toBeTrue();

    // Clean up
    unlink($inputImage);
    unlink($result);
});

it('still validates input in fake mode', function (): void {
    EpaperPipeline::fake();

    $browserStage = new BrowserStage;

    expect(fn (): string => $browserStage(null))
        ->toThrow(Exception::class, 'No HTML content or URL provided for browser rendering');
});

it('still validates file existence in fake mode', function (): void {
    EpaperPipeline::fake();

    $imageStage = new ImageStage;

    expect(fn (): string => $imageStage('/nonexistent/file.png'))
        ->toThrow(Exception::class, 'Invalid or missing image file');
});

function createFakeProcessedImage(?string $seed = null): string
{
    EpaperPipeline::fake($seed);

    $inputImage = tempnam(sys_get_temp_dir(), 'test_input_').'.png';
    $image = imagecreate(10, 10);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagefill($image, 0, 0, $white);
    imagepng($image, $inputImage);

    $imageStage = new ImageStage;
    $imageStage->format('png')->width(800)->height(480);

    $result = $imageStage($inputImage);

    unlink($inputImage);

    return $result;
}

it('produces identical bytes without a seed', function (): void {
    $firstImage = createFakeProcessedImage();
    $secondImage = createFakeProcessedImage();

    expect(file_get_contents($firstImage))->toBe(file_get_contents($secondImage));

    unlink($firstImage);
    unlink($secondImage);
});

it('produces different bytes for different seeds', function (): void {
    $firstImage = createFakeProcessedImage('seed-a');
    $secondImage = createFakeProcessedImage('seed-b');

    expect(file_get_contents($firstImage))->not->toBe(file_get_contents($secondImage));

    unlink($firstImage);
    unlink($secondImage);
});

it('produces identical bytes for the same seed', function (): void {
    $firstImage = createFakeProcessedImage('same-seed');
    $secondImage = createFakeProcessedImage('same-seed');

    expect(file_get_contents($firstImage))->toBe(file_get_contents($secondImage));

    unlink($firstImage);
    unlink($secondImage);
});

it('clears the seed when fake mode is restored', function (): void {
    EpaperPipeline::fake(seed: 'temporary-seed');
    expect(EpaperPipeline::getFakeSeed())->toBe('temporary-seed');

    EpaperPipeline::restore();
    expect(EpaperPipeline::getFakeSeed())->toBeNull();
});

it('deletes the browser screenshot and its placeholder after the pipeline writes its output', function (): void {
    EpaperPipeline::fake();

    $before = glob(sys_get_temp_dir().'/browsershot_fake_*') ?: [];
    $outputPath = sys_get_temp_dir().'/pipeline_output_'.uniqid().'.png';

    $result = (new EpaperPipeline)
        ->pipe((new BrowserStage)->html('<html><body>Test</body></html>'))
        ->pipe((new ImageStage)->outputPath($outputPath))
        ->process();

    expect($result)->toBe($outputPath)
        ->and(file_exists($result))->toBeTrue()
        ->and(glob(sys_get_temp_dir().'/browsershot_fake_*') ?: [])->toBe($before);

    unlink($result);
});

it('keeps the browser screenshot when it is the pipeline result but removes its placeholder', function (): void {
    EpaperPipeline::fake();

    $result = (new EpaperPipeline)
        ->pipe((new BrowserStage)->html('<html><body>Test</body></html>'))
        ->process();

    expect(file_exists($result))->toBeTrue()
        ->and(file_exists(substr((string) $result, 0, -4)))->toBeFalse();

    unlink($result);
});

it('deletes the browser screenshot when a later stage fails', function (): void {
    EpaperPipeline::fake();

    $before = glob(sys_get_temp_dir().'/browsershot_fake_*') ?: [];

    $failingStage = new class implements StageInterface
    {
        public function __invoke(mixed $payload): mixed
        {
            throw new RuntimeException('stage failed');
        }
    };

    expect(fn (): mixed => (new EpaperPipeline)
        ->pipe((new BrowserStage)->html('<html><body>Test</body></html>'))
        ->pipe($failingStage)
        ->process()
    )->toThrow(ProcessingException::class);

    expect(glob(sys_get_temp_dir().'/browsershot_fake_*') ?: [])->toBe($before);
});

it('cleans up browser stage files except the one to keep', function (): void {
    EpaperPipeline::fake();

    $browserStage = (new BrowserStage)->html('<html><body>Test</body></html>');
    $first = $browserStage(null);
    $second = $browserStage(null);

    $browserStage->cleanupTemporaryFiles(keep: $second);

    expect(file_exists($first))->toBeFalse()
        ->and(file_exists($second))->toBeTrue();

    unlink($second);
});
