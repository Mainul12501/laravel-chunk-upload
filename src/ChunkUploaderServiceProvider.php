<?php

namespace RemarkHB\ChunkUploader;

use Illuminate\Support\ServiceProvider;

class ChunkUploaderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chunk-uploader.php', 'chunk-uploader');
    }

    public function boot(): void
    {
        // Publish config
        $this->publishes([
            __DIR__.'/../config/chunk-uploader.php' => config_path('chunk-uploader.php'),
        ], 'chunk-uploader-config');

        // Load routes
        $this->loadRoutesFrom(__DIR__.'/../routes/routes.php');
    }
}
