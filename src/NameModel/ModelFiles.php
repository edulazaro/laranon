<?php

namespace EduLazaro\Laranon\NameModel;

use RuntimeException;

/**
 * The files of the name model and where they come from. They are too big for
 * the package, so laranon:install-model downloads them once. Each has its
 * version in its path: a new version of the package that needs other files
 * reports them as missing instead of reading old ones.
 *
 * The model is Davlan/distilbert-base-multilingual-cased-ner-hrl (AFL-3.0),
 * in the ONNX format published by Xenova. ONNX Runtime (MIT) is Microsoft's
 * library that runs it.
 */
final class ModelFiles
{
    private const MODEL_URL = 'https://huggingface.co/Xenova/distilbert-base-multilingual-cased-ner-hrl/resolve/c2a4dbf593c57f47004c5bc2d3770d311aee9c43/';

    private const MODEL_DIRECTORY = 'distilbert-ner-c2a4dbf5';

    private const RUNTIME_URL = 'https://github.com/microsoft/onnxruntime/releases/download/v1.32.0/';

    private const RUNTIME_DIRECTORY = 'onnxruntime-1.32.0';

    /** Platform => the archive of the runtime, its checksum and the library inside. */
    private const RUNTIMES = [
        'linux-x64' => [
            'archive' => 'onnxruntime-linux-x64-1.32.0.tgz',
            'sha256' => 'bb169b7e374731730d2ae406fb39de7be4b315f413a9132efe896261c31bb503',
            'library' => 'onnxruntime-linux-x64-1.32.0/lib/libonnxruntime.so.1.32.0',
        ],
        'linux-arm64' => [
            'archive' => 'onnxruntime-linux-aarch64-1.32.0.tgz',
            'sha256' => '81a46251dd90da4122f4b9ceb4433f836fbc79ee1eddffca7c09033af81a1939',
            'library' => 'onnxruntime-linux-aarch64-1.32.0/lib/libonnxruntime.so.1.32.0',
        ],
        'darwin-arm64' => [
            'archive' => 'onnxruntime-osx-arm64-1.32.0.tgz',
            'sha256' => '8ddca23f532b9d4fbb279ba9b08dab6c0ac94fdc9aec2eb44a1db7049216c043',
            'library' => 'onnxruntime-osx-arm64-1.32.0/lib/libonnxruntime.1.32.0.dylib',
        ],
        'windows-x64' => [
            'archive' => 'onnxruntime-win-x64-1.32.0.zip',
            'sha256' => 'aaa1d04fcf86bd31e84b90bc0cbde80e632bd0720dcc5d8ba05c4fe45c09d127',
            'library' => 'onnxruntime-win-x64-1.32.0/lib/onnxruntime.dll',
        ],
    ];

    private readonly string $platform;

    public function __construct(private readonly string $directory, ?string $platform = null)
    {
        $this->platform = $platform ?? self::currentPlatform();
    }

    public function model(): string
    {
        return $this->directory . '/' . self::MODEL_DIRECTORY . '/model.onnx';
    }

    public function vocabulary(): string
    {
        return $this->directory . '/' . self::MODEL_DIRECTORY . '/vocab.txt';
    }

    public function library(): string
    {
        return $this->directory . '/' . self::RUNTIME_DIRECTORY . '/' . basename($this->runtime()['library']);
    }

    /**
     * Whether every file is in place.
     */
    public function installed(): bool
    {
        return $this->pending() === [];
    }

    /**
     * The files still to download: where each goes, its address, its checksum
     * and, when it comes in an archive, its path inside it.
     *
     * @return array<string, array{url: string, sha256: string, inside: ?string}>
     */
    public function pending(): array
    {
        $runtime = $this->runtime();

        $files = [
            $this->library() => [
                'url' => self::RUNTIME_URL . $runtime['archive'],
                'sha256' => $runtime['sha256'],
                'inside' => $runtime['library'],
            ],
            $this->vocabulary() => [
                'url' => self::MODEL_URL . 'vocab.txt',
                'sha256' => 'fe0fda7c425b48c516fc8f160d594c8022a0808447475c1a7c6d6479763f310c',
                'inside' => null,
            ],
            $this->model() => [
                'url' => self::MODEL_URL . 'onnx/model_quantized.onnx',
                'sha256' => '24a0b98f4dd4cd92842f5a541272f86f760225a64a29928eddef14bdb2edb986',
                'inside' => null,
            ],
        ];

        return array_filter($files, fn (string $path) => ! is_file($path), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array{archive: string, sha256: string, library: string}
     */
    private function runtime(): array
    {
        return self::RUNTIMES[$this->platform] ?? throw new RuntimeException(
            "The laranon name model cannot run on [{$this->platform}]. It runs on: " . implode(', ', array_keys(self::RUNTIMES)) . '.',
        );
    }

    private static function currentPlatform(): string
    {
        $machine = strtolower(php_uname('m'));

        return strtolower(PHP_OS_FAMILY) . '-' . match ($machine) {
            'x86_64', 'amd64' => 'x64',
            'aarch64', 'arm64' => 'arm64',
            default => $machine,
        };
    }
}
