<?php

namespace App\Http\Controllers;

use App\Http\Requests\UnitScopedRequest;
use App\Http\Resources\AttachmentResource;
use App\Models\Attachment;
use App\Models\Ticket;
use App\Services\TicketTransitionService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Issue #1276 — ticket attachments live on the private `local` disk and are
 * only ever served through this authenticated, unit-scoped route.
 *
 * The same controller serves the web route (session cookie) and the API route
 * (Sanctum token). `/api/*` is a separate middleware group, so `SecurityHeaders`
 * does not run there — the download headers are set right here instead.
 */
class TicketAttachmentController extends Controller
{
    /**
     * Extensions safe to render inside the browser. Everything else — zip,
     * rar, docx, xlsx, anything unknown — is forced to download.
     */
    private const INLINE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'pdf'];

    /**
     * Browser-side caching is deliberately off: these are hospital documents,
     * and a cached copy outlives the unit scope that allowed the download.
     */
    private const DOWNLOAD_HEADERS = [
        'Cache-Control' => 'private, no-store, max-age=0',
        'X-Content-Type-Options' => 'nosniff',
        // #1567: the inline attachment (jpg/jpeg/png/pdf) is the only
        // browser-rendered document served from `/api/*`, and that group does
        // not run `SecurityHeaders` — so the framing guard must be set here.
        // On the web route `SecurityHeaders` sets the same value and Symfony's
        // header bag dedupes it into one.
        'X-Frame-Options' => 'DENY',
    ];

    /**
     * Issue #2140 — add one attachment to an existing ticket.
     *
     * The route's middleware (`abilities:tickets:write` +
     * `permission:manage_unit_tickets`) owns the permission gate; this method
     * re-checks the UNIT scope, the closed-ticket lock and the per-ticket
     * total exactly like the web upload paths do.
     *
     * The file is written before the transaction and deleted on every exit
     * that does not commit (#1303/#1615), so a rollback never strands it.
     */
    public function store(UnitScopedRequest $request, Ticket $ticket): JsonResponse
    {
        $result = $request->assertAccessibleUnit($ticket->unit_id);
        if ($result !== true) {
            return $result;
        }

        $accessibleIds = $request->accessibleIds();

        $request->validate([
            // Deliberately the web create form's allowlist, not the wider
            // completion list (`docx`/`xlsx` are out of scope for #2140).
            'file' => 'required|file|mimes:jpg,jpeg,png,pdf,zip,rar|max:5120',
        ]);

        $file = $request->file('file');
        /** @var UploadedFile $file */
        // #2200: the column is varchar(255); fold the client name through the
        // shared normaliser before it reaches the activity text, the row or a
        // download header.
        $name = Attachment::normalizeFileName($file->getClientOriginalName());
        $size = $file->getSize();
        $path = $file->store('attachments', 'local');

        if ($path === false) {
            Log::error('Failed to store ticket attachment on disk.', [
                'ticket_id' => $ticket->id,
                'file_name' => $name,
            ]);

            return response()->json(['message' => 'Failed to store the uploaded file.'], 500);
        }

        try {
            $outcome = DB::transaction(function () use ($ticket, $request, $name, $size, $path, $accessibleIds): Attachment|string {
                $row = TicketTransitionService::lockTicket($ticket->id);

                if ($row === null) {
                    return 'missing';
                }

                // #2378: a concurrent forward can move the ticket out of the
                // caller's scope before the upload acquires the lock.
                if (! in_array((int) $row->unit_id, array_map('intval', array_values($accessibleIds)), true)) {
                    return 'out-of-scope';
                }

                // #929/#1633: a closed (or archived) ticket is immutable. The
                // check runs on the locked row, never on the bound model.
                if (TicketTransitionService::isClosed($row)) {
                    return 'closed';
                }

                // #2140 owner decision: five attachments per ticket IN TOTAL —
                // the endpoint is repeatable, so a per-request cap alone would
                // allow unlimited uploads. Counted under the same row lock.
                if ($ticket->attachments()->count() >= Attachment::MAX_PER_TICKET) {
                    return 'limit';
                }

                $activity = $ticket->activities()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'attachment_added',
                    'description' => "پیوست «{$name}» به تیکت اضافه شد.",
                    'to_unit_id' => (int) $row->unit_id,
                    'is_internal' => false,
                ]);

                return $ticket->attachments()->create([
                    'user_id' => $request->user()->id,
                    'activity_id' => $activity->id,
                    'file_path' => $path,
                    'file_name' => $name,
                    'file_size' => $size,
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        if (! $outcome instanceof Attachment) {
            Storage::disk('local')->delete($path);

            return match ($outcome) {
                'missing' => response()->json(['message' => 'Ticket no longer exists.'], 422),
                'out-of-scope' => response()->json(['message' => 'Ticket not accessible.'], 403),
                'closed' => response()->json(['message' => 'Closed tickets cannot be edited.'], 422),
                default => response()->json([
                    'message' => 'This ticket already has the maximum of '.Attachment::MAX_PER_TICKET.' attachments.',
                ], 422),
            };
        }

        return response()->json([
            'success' => true,
            'data' => new AttachmentResource($outcome),
        ], 201);
    }

    public function show(Request $request, Ticket $ticket, Attachment $attachment): StreamedResponse
    {
        // Nested binding: an attachment of another ticket is not addressable
        // under this ticket at all.
        abort_unless((int) $attachment->ticket_id === (int) $ticket->id, 404);

        // Unit scope, re-checked at download time (not when the link was made).
        // API audit: an out-of-scope READ answers 404 so the client cannot
        // distinguish a hidden document from a missing one. The web route keeps
        // its historical 403 (and its URL-context redirect contract).
        if (! $request->user()?->can('view', $attachment)) {
            abort($request->is('api/*') ? 404 : 403);
        }

        $path = ltrim((string) $attachment->file_path, '/');

        // `file_path` is database data rather than request input, but a `..`
        // segment would let a stray value address a file outside the disk root.
        if (in_array('..', explode('/', $path), true)) {
            abort(404);
        }

        $disk = $this->localDisk();

        // A row whose file is gone must 404, never 500.
        abort_if($path === '' || ! $disk->exists($path), 404);

        $name = Attachment::normalizeFileName($attachment->file_name ?: basename($path));
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        // `response()`/`download()` set `Content-Type` from the file on disk
        // (`mimeType()`), never from anything the uploader supplied.
        if (in_array($extension, self::INLINE_EXTENSIONS, true)) {
            return $disk->response($path, $name, self::DOWNLOAD_HEADERS);
        }

        return $disk->download($path, $name, self::DOWNLOAD_HEADERS);
    }

    /**
     * `Storage::disk()` is typed as the filesystem contract, which does not
     * declare `response()`/`download()`. The app's `local` disk is a local
     * driver, so it always resolves to the adapter; the guard turns a config
     * change into a clear error instead of a fatal "method not found".
     */
    private function localDisk(): FilesystemAdapter
    {
        $disk = Storage::disk('local');

        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The [local] disk must resolve to a FilesystemAdapter.');
        }

        return $disk;
    }
}
