<?php

declare(strict_types=1);

namespace Bnussbau\EpaperPipeline\Stages;

use Bnussbau\EpaperPipeline\CreatesTemporaryFiles;
use Bnussbau\EpaperPipeline\EpaperPipeline;
use Bnussbau\EpaperPipeline\Exceptions\ProcessingException;
use Bnussbau\EpaperPipeline\FakeImageFactory;
use Bnussbau\EpaperPipeline\Model;
use Bnussbau\EpaperPipeline\StageInterface;
use Spatie\Browsershot\Browsershot;

/**
 * Browser stage for HTML to image rendering
 */
class BrowserStage implements CreatesTemporaryFiles, StageInterface
{
    /**
     * Default fallback values for browser dimensions
     */
    private const DEFAULT_WIDTH = 800;

    private const DEFAULT_HEIGHT = 480;

    private ?string $html = null;

    private ?string $url = null;

    private ?int $width = null;

    private ?int $height = null;

    private bool $useDefaultDimensions = false;

    /** @var array<string, mixed> */
    private array $browsershotOptions = [];

    private ?string $timezone = null;

    /**
     * Screenshot files this stage has written and not yet cleaned up
     *
     * @var array<int, string>
     */
    private array $temporaryFiles = [];

    public function __construct(private readonly ?Browsershot $browsershotInstance = null) {}

    /**
     * Set HTML content to render
     */
    public function html(string $html): self
    {
        $this->html = $html;

        return $this;
    }

    /**
     * Set URL to render (alternative to HTML content; mutually exclusive with html())
     */
    public function url(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    /**
     * Set browser viewport width
     */
    public function width(int $width): self
    {
        $this->width = $width;

        return $this;
    }

    /**
     * Set browser viewport height
     */
    public function height(int $height): self
    {
        $this->height = $height;

        return $this;
    }

    /**
     * Configure Browsershot options
     */
    public function setBrowsershotOption(string $name, mixed $value): self
    {
        $this->browsershotOptions[$name] = $value;

        return $this;
    }

    /**
     * Set the timezone for the Browsershot environment.
     *
     * Example: 'UTC', 'America/New_York', 'Europe/Berlin'
     */
    public function timezone(string $timezone): self
    {
        $this->timezone = $timezone;

        return $this;
    }

    /**
     * Use default dimensions instead of model dimensions
     */
    public function useDefaultDimensions(): self
    {
        $this->useDefaultDimensions = true;

        return $this;
    }

    /**
     * Configure the stage from a model
     */
    public function configureFromModel(Model $model): self
    {
        // Only set dimensions if they haven't been explicitly set by the user
        // and we're not using default dimensions
        if (! $this->useDefaultDimensions) {
            if ($this->width === null) {
                $this->width = $model->getWidth();
            }
            if ($this->height === null) {
                $this->height = $model->getHeight();
            }
        } else {
            // When using default dimensions, set them if not already set
            if ($this->width === null) {
                $this->width = self::DEFAULT_WIDTH;
            }
            if ($this->height === null) {
                $this->height = self::DEFAULT_HEIGHT;
            }
        }

        return $this;
    }

    /**
     * Process the payload through this stage
     *
     * The PNG is written to the system temp directory. When the stage runs inside
     * {@see EpaperPipeline}, the pipeline deletes it once a later stage has produced
     * its output. When the PNG is the final result (or the stage is invoked directly),
     * the caller owns the file and is responsible for deleting it.
     *
     * @param  mixed  $payload  The payload to process (ignored, HTML should be set on stage)
     * @return string The path to the generated PNG image
     *
     * @throws ProcessingException
     */
    public function __invoke(mixed $payload): string
    {
        $hasHtml = $this->html !== null && $this->html !== '';
        $hasUrl = $this->url !== null && $this->url !== '';

        if ($hasHtml && $hasUrl) {
            throw new ProcessingException('Provide either HTML content or a URL, not both. Use html() or url().');
        }

        if (! $hasHtml && ! $hasUrl) {
            throw new ProcessingException('No HTML content or URL provided for browser rendering. Use html() or url() method to set content or URL.');
        }

        if (EpaperPipeline::isFake()) {
            return $this->createMockImage();
        }

        $placeholder = $this->reserveTemporaryName('browsershot_');
        $tempFile = $placeholder.'.png';

        try {

            // Configure Browsershot - URL or HTML, use provided instance or create default
            if ($hasUrl && $this->url !== null) {
                if ($this->browsershotInstance instanceof Browsershot) {
                    $browsershot = (clone $this->browsershotInstance)->setUrl($this->url);
                } else {
                    $browsershot = Browsershot::url($this->url);
                }
            } else {
                $html = $this->html ?? '';
                if ($this->browsershotInstance instanceof Browsershot) {
                    $browsershot = (clone $this->browsershotInstance)->setHtml($html);
                } else {
                    $browsershot = Browsershot::html($html);
                }
            }

            $browsershot = $browsershot
                ->windowSize($this->width ?? self::DEFAULT_WIDTH, $this->height ?? self::DEFAULT_HEIGHT)
                ->setScreenshotType('png');

            // Override timezone if explicitly provided
            if ($this->timezone !== null) {
                $browsershot = $browsershot->setEnvironmentOptions(['TZ' => $this->timezone]);
            }

            // Apply custom options
            foreach ($this->browsershotOptions as $name => $value) {
                $browsershot = $browsershot->setOption($name, $value);
            }

            // Generate the image
            $browsershot->save($tempFile);

            if (! file_exists($tempFile)) {
                throw new ProcessingException('Failed to generate browser screenshot');
            }

            $this->temporaryFiles[] = $tempFile;

            return $tempFile;
        } catch (\Exception $e) {
            $this->deleteFile($tempFile);

            throw new ProcessingException(
                'Browser rendering failed: '.$e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        } finally {
            $this->deleteFile($placeholder);
        }
    }

    /**
     * Delete the screenshot files this stage has written, except the one to keep
     */
    public function cleanupTemporaryFiles(?string $keep = null): void
    {
        foreach ($this->temporaryFiles as $temporaryFile) {
            if ($temporaryFile !== $keep) {
                $this->deleteFile($temporaryFile);
            }
        }

        $this->temporaryFiles = [];
    }

    /**
     * Reserve a unique name in the temp directory.
     *
     * Browsershot needs a file extension, so the screenshot is written to the
     * returned name plus ".png". The returned placeholder file keeps that name
     * unique while the screenshot is written and must be deleted afterwards.
     *
     * @throws ProcessingException
     */
    private function reserveTemporaryName(string $prefix): string
    {
        $placeholder = tempnam(sys_get_temp_dir(), $prefix);

        if ($placeholder === false) {
            throw new ProcessingException('Failed to create temporary file in '.sys_get_temp_dir());
        }

        return $placeholder;
    }

    private function deleteFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Create a mock image file for testing
     */
    private function createMockImage(): string
    {
        $placeholder = $this->reserveTemporaryName('browsershot_fake_');
        $tempFile = $placeholder.'.png';

        try {
            $width = self::DEFAULT_WIDTH;
            $height = self::DEFAULT_HEIGHT;

            $image = imagecreate($width, $height);
            if ($image === false) {
                throw new ProcessingException('Failed to create mock image');
            }

            FakeImageFactory::fill($image, $width, $height, EpaperPipeline::getFakeSeed());
            imagepng($image, $tempFile);

            $this->temporaryFiles[] = $tempFile;

            return $tempFile;
        } finally {
            $this->deleteFile($placeholder);
        }
    }
}
