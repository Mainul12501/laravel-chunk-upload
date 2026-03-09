<?php

namespace RemarkHB\ChunkUploader\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ChunkUploadController extends Controller
{
    /**
     * Receive one chunk and store it in storage/app/<chunk_dir>/{upload_id}/chunk_{index}
     */
    public function uploadChunk(Request $request)
    {
        $maxKb = (int) config('chunk-uploader.max_chunk_kb', 10240);

        $request->validate([
            'upload_id'     => 'required|string|max:100',
            'chunk_index'   => 'required|integer|min:0',
            'total_chunks'  => 'required|integer|min:1|max:10000',
            'file_name'     => 'required|string|max:255',
            'file_size'     => 'required|integer|min:1',
            'file_type'     => 'nullable|string|max:100',
            'chunk'         => "required|file|max:{$maxKb}",
        ]);

        $uploadId = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $request->upload_id);
        $index = (int) $request->chunk_index;

        $chunkDir = trim((string) config('chunk-uploader.chunk_dir', 'chunks'), '/');
        $dir = "{$chunkDir}/{$uploadId}";

        Storage::disk('local')->makeDirectory($dir);
        Storage::disk('local')->putFileAs($dir, $request->file('chunk'), "chunk_{$index}");

        return response()->json([
            'ok' => true,
            'upload_id' => $uploadId,
            'received_chunk' => $index,
        ]);
    }

/**
 * Get upload status for resume (which chunks exist).
 * Returns: { ok: true, upload_id: "...", received: [0,2,3], total_chunks: null }
 * You can optionally pass ?total_chunks=N to also return missing chunks.
 */
public function status(Request $request, string $upload_id)
{
    $uploadId = preg_replace('/[^a-zA-Z0-9\-_]/', '', $upload_id);

    $chunkDir = trim((string) config('chunk-uploader.chunk_dir', 'chunks'), '/');
    $dir = "{$chunkDir}/{$uploadId}";

    if (!Storage::disk('local')->exists($dir)) {
        return response()->json([
            'ok' => true,
            'upload_id' => $uploadId,
            'received' => [],
            'missing' => [],
            'total_chunks' => $request->query('total_chunks'),
        ]);
    }

    $files = Storage::disk('local')->files($dir);
    $received = [];

    foreach ($files as $f) {
        if (preg_match('/chunk_(\d+)$/', $f, $m)) {
            $received[] = (int) $m[1];
        }
    }

    sort($received);

    $total = $request->query('total_chunks');
    $missing = [];
    if ($total !== null && is_numeric($total)) {
        $total = (int) $total;
        $set = array_flip($received);
        for ($i = 0; $i < $total; $i++) {
            if (!isset($set[$i])) $missing[] = $i;
        }
    }

    return response()->json([
        'ok' => true,
        'upload_id' => $uploadId,
        'received' => $received,
        'missing' => $missing,
        'total_chunks' => $total,
    ]);
}

    /**
     * Merge all chunks into one final file in storage/app/public/<final_dir>/
     */
    public function completeUpload(Request $request)
    {
        $request->validate([
            'upload_id'     => 'required|string|max:100',
            'total_chunks'  => 'required|integer|min:1|max:10000',
            'file_name'     => 'required|string|max:255',
        ]);

        $uploadId = preg_replace('/[^a-zA-Z0-9\-_]/', '', (string) $request->upload_id);
        $total = (int) $request->total_chunks;

        $chunkDir = trim((string) config('chunk-uploader.chunk_dir', 'chunks'), '/');
        $finalDir = trim((string) config('chunk-uploader.final_dir', 'videos'), '/');
        $lockName = (string) config('chunk-uploader.merge_lock', 'merge.lock');

        $dir = "{$chunkDir}/{$uploadId}";

        // Check chunks exist
        for ($i = 0; $i < $total; $i++) {
            if (!Storage::disk('local')->exists("{$dir}/chunk_{$i}")) {
                return response()->json([
                    'ok' => false,
                    'message' => "Missing chunk {$i}",
                    'missing_chunk' => $i,
                ], 422);
            }
        }

        // Determine final filename
        $original = (string) $request->file_name;
        $ext = pathinfo($original, PATHINFO_EXTENSION);
        $ext = $ext ? strtolower($ext) : 'bin';

        $base = pathinfo($original, PATHINFO_FILENAME);
        $base = Str::slug($base) ?: 'file';

        $strategy = (string) config('chunk-uploader.filename_strategy', 'random');
        if ($strategy === 'original') {
            $finalName = $base.'.'.$ext;
        } else {
            $finalName = $base.'-'.Str::random(10).'.'.$ext;
        }

        Storage::disk('public')->makeDirectory($finalDir);
        $finalPath = "{$finalDir}/{$finalName}";

        // Merge lock (avoid double merge)
        $lockPath = "{$dir}/{$lockName}";
        if (Storage::disk('local')->exists($lockPath)) {
            return response()->json([
                'ok' => false,
                'message' => 'Merge already in progress. Try again.',
            ], 409);
        }

        Storage::disk('local')->put($lockPath, now()->toDateTimeString());

        try {
            $destination = Storage::disk('public')->path($finalPath);
            $out = fopen($destination, 'ab');
            if ($out === false) {
                throw new \RuntimeException('Cannot open destination file for writing.');
            }

            for ($i = 0; $i < $total; $i++) {
                $chunkFile = Storage::disk('local')->path("{$dir}/chunk_{$i}");
                $in = fopen($chunkFile, 'rb');
                if ($in === false) {
                    fclose($out);
                    throw new \RuntimeException("Cannot open chunk {$i}.");
                }

                stream_copy_to_stream($in, $out);
                fclose($in);
            }

            fclose($out);

            // Cleanup
            for ($i = 0; $i < $total; $i++) {
                Storage::disk('local')->delete("{$dir}/chunk_{$i}");
            }
            Storage::disk('local')->delete($lockPath);
            Storage::disk('local')->deleteDirectory($dir);

            return response()->json([
                'ok' => true,
                'file' => [
                    'name' => $finalName,
                    'path' => $finalPath,
                    'url'  => asset("storage/{$finalPath}"),
                ],
            ]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($lockPath);

            return response()->json([
                'ok' => false,
                'message' => 'Merge failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
