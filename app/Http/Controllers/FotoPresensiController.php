<?php

namespace App\Http\Controllers;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photo of the person just scanned at the attendance kiosk. The route
 * requires a signed-in user and a signed link (made by KiosPresensi, valid
 * for two minutes), so a device account sees only the photo of the card it
 * just read, without any right to view students or staff. The viewer must
 * be active and hold Pindai:PresensiHarian. Only a path inside the photo
 * folder is ever served (UserService::pathFotoUntukDisajikan).
 */
class FotoPresensiController extends Controller
{
    public function __invoke(Request $request, User $user, UserService $userService): StreamedResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();

        abort_unless($viewer->status_aktif && $viewer->can('Pindai:PresensiHarian'), 403);

        $path = $userService->pathFotoUntukDisajikan($user);

        abort_if($path === null, 404);

        return Storage::disk(UserService::FOTO_DISK)->response($path, null, [
            'Cache-Control' => 'private, max-age=120',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
