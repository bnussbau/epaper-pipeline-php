<?php

declare(strict_types=1);

namespace Bnussbau\EpaperPipeline;

/**
 * A stage that writes intermediate files which the pipeline should delete after processing
 */
interface CreatesTemporaryFiles
{
    /**
     * Delete the temporary files the stage has written, except the one to keep
     *
     * @param  string|null  $keep  Path that must not be deleted (e.g. the pipeline result)
     */
    public function cleanupTemporaryFiles(?string $keep = null): void;
}
