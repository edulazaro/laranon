<?php

namespace EduLazaro\Laranon\NameModel;

use FFI;
use FFI\CData;
use RuntimeException;

/**
 * Runs the name model with ONNX Runtime, Microsoft's native library, through
 * PHP's FFI extension. Only what a model that reads token ids and scores each
 * token needs.
 *
 * Adapted from ankane/onnxruntime-php (MIT License):
 *
 * Copyright (c) Microsoft Corporation
 * Copyright (c) 2022-2026 Andrew Kane
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */
final class OnnxSession
{
    /** The version of the C API declared below. Newer libraries still serve it. */
    private const API_VERSION = 24;

    private const LOG_ERRORS = 3;

    private const FLOAT = 1;

    private const INT64 = 7;

    /**
     * The start of the OrtApi struct, up to the last function used. It is a
     * table of function pointers, so every entry must stay, in this order,
     * even the ones not used (declared as plain pointers).
     *
     * @see https://github.com/microsoft/onnxruntime/blob/main/include/onnxruntime/core/session/onnxruntime_c_api.h
     */
    private const HEADER = <<<'C'
        typedef struct OrtApi {
            void *CreateStatus, *GetErrorCode;
            const char* (*GetErrorMessage)(const void* status);
            void* (*CreateEnv)(int log_level, const char* log_id, void** out);
            void *CreateEnvWithCustomLogger, *EnableTelemetryEvents;
            void* (*DisableTelemetryEvents)(const void* env);
            void* (*CreateSession)(const void* env, const char* model_path, const void* options, void** out);
            void *CreateSessionFromArray;
            void* (*Run)(void* session, const void* run_options, const char* const* input_names, void* const* inputs, size_t input_len, const char* const* output_names, size_t output_names_len, void** outputs);
            void* (*CreateSessionOptions)(void** options);
            void *SetOptimizedModelFilePath, *CloneSessionOptions, *SetSessionExecutionMode, *EnableProfiling, *DisableProfiling;
            void *EnableMemPattern, *DisableMemPattern, *EnableCpuMemArena, *DisableCpuMemArena, *SetSessionLogId;
            void *SetSessionLogVerbosityLevel, *SetSessionLogSeverityLevel, *SetSessionGraphOptimizationLevel;
            void* (*SetIntraOpNumThreads)(void* options, int threads);
            void* (*SetInterOpNumThreads)(void* options, int threads);
            void *CreateCustomOpDomain, *CustomOpDomain_Add, *AddCustomOpDomain, *RegisterCustomOpsLibrary, *SessionGetInputCount;
            void *SessionGetOutputCount, *SessionGetOverridableInitializerCount, *SessionGetInputTypeInfo, *SessionGetOutputTypeInfo;
            void *SessionGetOverridableInitializerTypeInfo, *SessionGetInputName, *SessionGetOutputName, *SessionGetOverridableInitializerName;
            void *CreateRunOptions, *RunOptionsSetRunLogVerbosityLevel, *RunOptionsSetRunLogSeverityLevel, *RunOptionsSetRunTag;
            void *RunOptionsGetRunLogVerbosityLevel, *RunOptionsGetRunLogSeverityLevel, *RunOptionsGetRunTag, *RunOptionsSetTerminate;
            void *RunOptionsUnsetTerminate, *CreateTensorAsOrtValue;
            void* (*CreateTensorWithDataAsOrtValue)(const void* memory, void* data, size_t bytes, const int64_t* shape, size_t shape_len, int type, void** out);
            void *IsTensor;
            void* (*GetTensorMutableData)(void* value, void** out);
            void *FillStringTensor, *GetStringTensorDataLength, *GetStringTensorContent, *CastTypeInfoToTensorInfo, *GetOnnxTypeFromTypeInfo;
            void *CreateTensorTypeAndShapeInfo, *SetTensorElementType, *SetDimensions;
            void* (*GetTensorElementType)(const void* info, int* out);
            void *GetDimensionsCount, *GetDimensions, *GetSymbolicDimensions;
            void* (*GetTensorShapeElementCount)(const void* info, size_t* out);
            void* (*GetTensorTypeAndShape)(const void* value, void** out);
            void *GetTypeInfo, *GetValueType, *CreateMemoryInfo;
            void* (*CreateCpuMemoryInfo)(int allocator, int memory, void** out);
            void *CompareMemoryInfo, *MemoryInfoGetName, *MemoryInfoGetId, *MemoryInfoGetMemType, *MemoryInfoGetType, *AllocatorAlloc;
            void *AllocatorFree, *AllocatorGetInfo, *GetAllocatorWithDefaultOptions, *AddFreeDimensionOverride, *GetValue, *GetValueCount;
            void *CreateValue, *CreateOpaqueValue, *GetOpaqueValue, *KernelInfoGetAttribute_float, *KernelInfoGetAttribute_int64;
            void *KernelInfoGetAttribute_string, *KernelContext_GetInputCount, *KernelContext_GetOutputCount, *KernelContext_GetInput;
            void *KernelContext_GetOutput, *ReleaseEnv;
            void (*ReleaseStatus)(void* status);
            void (*ReleaseMemoryInfo)(void* memory);
            void (*ReleaseSession)(void* session);
            void (*ReleaseValue)(void* value);
            void *ReleaseRunOptions, *ReleaseTypeInfo;
            void (*ReleaseTensorTypeAndShapeInfo)(void* info);
            void (*ReleaseSessionOptions)(void* options);
        } OrtApi;

        typedef struct OrtApiBase {
            const OrtApi* (*GetApi)(uint32_t version);
            const char* (*GetVersionString)(void);
        } OrtApiBase;

        const OrtApiBase* OrtGetApiBase(void);
        C;

    private readonly FFI $ffi;

    private readonly CData $api;

    private readonly CData $env;

    private readonly CData $memory;

    private readonly CData $session;

    /**
     * @param string $library path of the ONNX Runtime library
     * @param string $model path of the .onnx file
     */
    public function __construct(string $library, string $model, int $threads = 2)
    {
        $this->ffi = FFI::cdef(self::HEADER, $library);

        $api = ($this->ffi->OrtGetApiBase()[0]->GetApi)(self::API_VERSION);

        if ($api === null) {
            throw new RuntimeException("The ONNX Runtime library [{$library}] is too old.");
        }

        $this->api = $api[0];

        // The environment is never released: PHP does not say in which order
        // objects are destroyed when the process ends.
        $this->env = $this->pointer(fn (CData $out) => ($this->api->CreateEnv)(self::LOG_ERRORS, 'laranon', $out));
        $this->check(($this->api->DisableTelemetryEvents)($this->env));

        // Memory of the CPU: OrtArenaAllocator, OrtMemTypeDefault.
        $this->memory = $this->pointer(fn (CData $out) => ($this->api->CreateCpuMemoryInfo)(1, 0, $out));

        $options = $this->pointer(fn (CData $out) => ($this->api->CreateSessionOptions)($out));

        try {
            $this->check(($this->api->SetIntraOpNumThreads)($options, $threads));
            $this->check(($this->api->SetInterOpNumThreads)($options, 1));

            $this->session = $this->pointer(fn (CData $out) => ($this->api->CreateSession)($this->env, $this->nativePath($model), $options, $out));
        } finally {
            ($this->api->ReleaseSessionOptions)($options);
        }
    }

    public function __destruct()
    {
        if (isset($this->session)) {
            ($this->api->ReleaseSession)($this->session);
        }

        if (isset($this->memory)) {
            ($this->api->ReleaseMemoryInfo)($this->memory);
        }
    }

    /**
     * The scores the model gives to every token, one after another: as many
     * per token as labels it has.
     *
     * @param array<int, int> $ids
     * @return array<int, float>
     */
    public function logits(array $ids): array
    {
        $count = count($ids);
        $shape = $this->int64([1, $count]);
        $tensors = [];
        $outputs = $this->ffi->new('void*[1]');

        try {
            // The tensors read these buffers, so they live as long as them.
            $buffers = [$this->int64($ids), $this->int64(array_fill(0, $count, 1))];

            foreach ($buffers as $buffer) {
                $tensors[] = $this->pointer(fn (CData $out) => ($this->api->CreateTensorWithDataAsOrtValue)(
                    $this->memory, FFI::addr($buffer), FFI::sizeof($buffer), $shape, 2, self::INT64, $out,
                ));
            }

            [$inputNames, $inputStrings] = $this->strings(['input_ids', 'attention_mask']);
            [$outputNames, $outputStrings] = $this->strings(['logits']);

            $inputs = $this->ffi->new('void*[2]');
            $inputs[0] = $tensors[0];
            $inputs[1] = $tensors[1];

            $this->check(($this->api->Run)($this->session, null, $inputNames, $inputs, 2, $outputNames, 1, $outputs));

            return $this->floats($outputs[0]);
        } finally {
            foreach ($tensors as $tensor) {
                ($this->api->ReleaseValue)($tensor);
            }

            if ($outputs[0] !== null) {
                ($this->api->ReleaseValue)($outputs[0]);
            }
        }
    }

    /**
     * @return array<int, float>
     */
    private function floats(CData $value): array
    {
        $info = $this->pointer(fn (CData $out) => ($this->api->GetTensorTypeAndShape)($value, $out));

        try {
            $type = $this->ffi->new('int');
            $this->check(($this->api->GetTensorElementType)($info, FFI::addr($type)));

            if ($type->cdata !== self::FLOAT) {
                throw new RuntimeException('The name model does not return numbers of the expected type.');
            }

            $size = $this->ffi->new('size_t');
            $this->check(($this->api->GetTensorShapeElementCount)($info, FFI::addr($size)));
        } finally {
            ($this->api->ReleaseTensorTypeAndShapeInfo)($info);
        }

        $data = $this->pointer(fn (CData $out) => ($this->api->GetTensorMutableData)($value, $out));

        return array_values(unpack('f*', FFI::string($this->ffi->cast('char*', $data), $size->cdata * 4)));
    }

    /**
     * @param array<int, int> $numbers
     */
    private function int64(array $numbers): CData
    {
        $count = count($numbers);
        $buffer = $this->ffi->new("int64_t[{$count}]");
        FFI::memcpy($buffer, pack('q*', ...$numbers), $count * 8);

        return $buffer;
    }

    /**
     * A C array of strings, and the strings it points to, which the caller
     * must keep while the array is in use.
     *
     * @param array<int, string> $strings
     * @return array{0: CData, 1: array<int, CData>}
     */
    private function strings(array $strings): array
    {
        $pointers = $this->ffi->new('char*[' . count($strings) . ']');
        $buffers = [];

        foreach ($strings as $i => $string) {
            $buffers[$i] = $this->ffi->new('char[' . (strlen($string) + 1) . ']');
            FFI::memcpy($buffers[$i], $string, strlen($string));
            $pointers[$i] = $this->ffi->cast('char*', $buffers[$i]);
        }

        return [$pointers, $buffers];
    }

    /**
     * Calls a function that writes a pointer in its last argument.
     *
     * @param callable(CData): mixed $call
     */
    private function pointer(callable $call): CData
    {
        $out = $this->ffi->new('void*');
        $this->check($call(FFI::addr($out)));

        return $out;
    }

    private function check(mixed $status): void
    {
        if ($status !== null) {
            $message = ($this->api->GetErrorMessage)($status);
            ($this->api->ReleaseStatus)($status);

            throw new RuntimeException("ONNX Runtime: {$message}");
        }
    }

    /**
     * Windows takes paths in UTF-16. PHP ends every string with one zero byte
     * and UTF-16 needs two.
     */
    private function nativePath(string $path): string
    {
        return PHP_OS_FAMILY === 'Windows' ? mb_convert_encoding($path, 'UTF-16LE', 'UTF-8') . "\0" : $path;
    }
}
