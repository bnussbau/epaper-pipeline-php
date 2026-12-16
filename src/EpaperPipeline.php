<?php

declare(strict_types=1);

namespace Bnussbau\EpaperPipeline;

use Bnussbau\EpaperPipeline\Exceptions\ProcessingException;
use League\Pipeline\Pipeline;

/**
 * Main pipeline class for e-paper image processing
 */
class EpaperPipeline
{
    private ?Model $model = null;

    private Pipeline $pipeline;

    /** @var array<int, StageInterface> */
    private array $stages = [];

    private static bool $isFake = false;

    private static ?string $fakeSeed = null;

    public function __construct()
    {
        $this->pipeline = new Pipeline;
    }

    /**
     * Set the model for automatic configuration
     */
    public function model(Model $model): self
    {
        $this->model = $model;

        return $this;
    }

    /**
     * Get the current model
     */
    public function getModel(): ?Model
    {
        return $this->model;
    }

    /**
     * Add a stage to the pipeline
     */
    public function pipe(StageInterface $stage): self
    {
        // Automatically configure the stage with the model if it's set
        if ($this->model instanceof Model && method_exists($stage, 'configureFromModel')) {
            $stage->configureFromModel($this->model);
        }

        $this->stages[] = $stage;
        $this->pipeline = $this->pipeline->pipe(fn ($payload): mixed => $stage($payload));

        return $this;
    }

    /**
     * Process the pipeline
     *
     * Intermediate files written by stages (e.g. the BrowserStage screenshot) are
     * deleted afterwards. The final result is kept and owned by the caller.
     *
     * @return mixed The processed result
     *
     * @throws ProcessingException
     */
    public function process(): mixed
    {
        $result = null;

        try {
            $result = $this->pipeline->process(null);

            return $result;
        } catch (\Exception $e) {
            throw new ProcessingException(
                'Pipeline processing failed: '.$e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        } finally {
            $this->cleanupTemporaryFiles(is_string($result) ? $result : null);
        }
    }

    /**
     * Let stages delete their intermediate files, keeping the pipeline result
     */
    private function cleanupTemporaryFiles(?string $keep): void
    {
        foreach ($this->stages as $stage) {
            if ($stage instanceof CreatesTemporaryFiles) {
                $stage->cleanupTemporaryFiles($keep);
            }
        }
    }

    /**
     * Enable fake mode for testing - prevents actual Browsershot and Imagick operations.
     *
     * @param  string|null  $seed  When set, mock images are deterministic but distinct per seed value.
     */
    public static function fake(?string $seed = null): void
    {
        self::$isFake = true;
        self::$fakeSeed = $seed;
    }

    /**
     * Disable fake mode
     */
    public static function restore(): void
    {
        self::$isFake = false;
        self::$fakeSeed = null;
    }

    /**
     * Check if fake mode is enabled
     */
    public static function isFake(): bool
    {
        return self::$isFake;
    }

    /**
     * Get the current fake mode seed, if any.
     */
    public static function getFakeSeed(): ?string
    {
        return self::$fakeSeed;
    }
}
