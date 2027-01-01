<?php

namespace App\Services\Support;

use App\Helpers\Common;
use App\Helpers\StorageHelper;
use App\Models\ChildFileManagement;
use App\Models\Support;
use App\Models\SupportChatMessage;
use App\Models\SupportMessages;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Support rule 8 (H6 / N2): files of a support ticket live in their own encrypted area, one folder per ticket,
 * never in the employee's HR folder. Stored shape in support.attachments, support_messages.attachments and
 * support_chat_messages.attachment: [{"Filename": "shot.png", "path": "<org code>/support/<ticket id>/<uuid>.enc"}].
 *
 * Older rows are only read, never moved:
 *   {"Filename", "Child_id"}               a child_file_management row (employee folder)
 *   "support_attachments/<id>/<uuid>/x.pdf"  a plain file written through StorageHelper
 *   "support_attachments/<time>_x.pdf"       a plain file on the server's local 'public' disk
 */
class TicketFiles
{
    /** Shown in the browser; every other type is downloaded. No html/svg here: they could run script on our domain. */
    private const INLINE = [
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime',
    ];

    /** Validation messages for the two field names the forms use. */
    public const MESSAGES = [
        'attachments.*.max' => 'Each file can be up to 20 MB.',
        'attachment.*.max'  => 'Each file can be up to 20 MB.',
    ];

    /** Rules for one uploaded file: 20 MB at most, not empty, of the form's types. */
    public static function rules(string $mimes): array
    {
        return ['nullable', 'file', function ($attribute, $file, $fail) {
            if ($file instanceof UploadedFile && $file->isValid() && $file->getSize() === 0) {
                $fail('The file "' . $file->getClientOriginalName() . '" is empty.');
            }
        }, 'max:' . Common::UPLOAD_MAX_KB, 'mimes:' . $mimes];
    }

    /**
     * Stores the uploads of one message, all or none.
     * @throws ValidationException on $field when a file cannot be stored
     */
    public static function store(Support $ticket, ?array $files, string $field = 'attachments'): array
    {
        $stored = [];
        $folder = \App\Models\Resort::whereKey($ticket->resort_id)->value('resort_id') . '/support/' . $ticket->id . '/';
        foreach ($files ?? [] as $file) {
            $path = $folder . Str::uuid() . '.enc';
            try {
                $ok = StorageHelper::put($path, Common::encryptFileBytes($file->getContent()), ['ContentType' => 'application/octet-stream']);
            } catch (\Throwable $e) {
                \Log::error('Support file upload failed for ticket ' . $ticket->id . ': ' . $e->getMessage());
                $ok = false;
            }
            if (!$ok) {
                self::delete($stored);
                throw ValidationException::withMessages([$field => 'The file "' . $file->getClientOriginalName() . '" could not be uploaded. Please try again.']);
            }
            $stored[] = ['Filename' => $file->getClientOriginalName(), 'path' => $path];
        }
        return $stored;
    }

    /** Removes files just stored for a message that was not saved after all. */
    public static function delete(array $stored): void
    {
        try {
            $stored && StorageHelper::delete(array_column($stored, 'path'));
        } catch (\Throwable $e) {
            \Log::warning('Support file cleanup failed: ' . $e->getMessage());
        }
    }

    /** Any stored shape => [['name' => ..., 'key' => ..., 'source' => ...]]. The key names the file in the download address. */
    public static function entries(?string $json): array
    {
        $list = json_decode((string) $json, true);
        if (is_string($list) || isset($list['Filename'])) {
            $list = [$list];
        }
        $entries = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if (is_string($item) && $item !== '') {
                $entry = ['name' => basename($item), 'source' => ['old_path' => $item]];
            } elseif (is_array($item) && !empty($item['path'])) {
                $entry = ['name' => $item['Filename'] ?? 'file', 'source' => ['path' => $item['path']]];
            } elseif (is_array($item) && !empty($item['Child_id'])) {
                $entry = ['name' => $item['Filename'] ?? 'file', 'source' => ['child' => (int) $item['Child_id']]];
            } else {
                continue;
            }
            $entries[] = $entry + ['key' => substr(hash('sha256', json_encode($entry['source'])), 0, 32)];
        }
        return $entries;
    }

    /** What a page or the app may see of the files: name and key, never the storage path. */
    public static function forView(?string $json): array
    {
        return array_map(fn ($e) => ['name' => $e['name'], 'key' => $e['key']], self::entries($json));
    }

    /** The file's readable bytes, or null when it is missing or cannot be opened. */
    public static function read(array $entry, int $resortId): ?string
    {
        $source = $entry['source'];
        try {
            if (isset($source['path'])) {
                return Common::decryptFileBytes((string) StorageHelper::get($source['path']));
            }
            if (isset($source['child'])) {
                $row = ChildFileManagement::where('resort_id', $resortId)->find($source['child']);
                $bytes = $row ? StorageHelper::get($row->File_Path) : null;
                return $bytes !== null && ($row->is_secure == 1 || str_ends_with($row->File_Path, '.enc')) ? Common::decryptFileBytes($bytes) : $bytes;
            }
            $old = ltrim($source['old_path'], '/');
            return StorageHelper::exists($old) ? StorageHelper::get($old) : Storage::disk('public')->get($old);
        } catch (\Throwable $e) {
            \Log::warning('Support file could not be opened: ' . $e->getMessage());
            return null;
        }
    }

    /** Sends one file of a ticket the caller has already checked with visibleTo() / visibleToAdmin(). */
    public static function download(Support $ticket, string $key)
    {
        $entry = collect([$ticket->attachments])
            ->merge(SupportMessages::where('ticket_id', $ticket->id)->whereNotNull('attachments')->pluck('attachments'))
            ->merge(SupportChatMessage::where('support_id', $ticket->id)->whereNotNull('attachment')->pluck('attachment'))
            ->flatMap(fn ($json) => self::entries($json))
            ->firstWhere('key', $key);
        $bytes = $entry ? self::read($entry, (int) $ticket->resort_id) : null;
        abort_if($bytes === null, 404, 'This file is no longer available.');

        $type = self::INLINE[strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION))] ?? null;
        return response()->streamDownload(function () use ($bytes) {
            echo $bytes;
        }, str_replace(['/', '\\'], '-', $entry['name']), [
            'Content-Type' => $type ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ], $type ? 'inline' : 'attachment');
    }
}
