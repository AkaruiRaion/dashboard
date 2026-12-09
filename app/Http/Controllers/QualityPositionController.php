<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\MoonShine\Resources\DataEntry\QualityPositionsResource;
use App\Services\DataEntry\QualityPositionRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class QualityPositionController extends Controller
{
    public function update(Request $request, int $position, QualityPositionRegister $register): JsonResponse|RedirectResponse
    {
        return $this->save($request, $position, $register, delete: false);
    }

    public function destroy(Request $request, int $position, QualityPositionRegister $register): JsonResponse|RedirectResponse
    {
        return $this->save($request, $position, $register, delete: true);
    }

    private function save(Request $request, int $position, QualityPositionRegister $register, bool $delete): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSuperUser(), 403);
        $version = $request->validate(['version' => ['required', 'integer', 'min:1', 'max:4294967294']])['version'];
        $register->correct($position, (int) $version, $user, $delete ? null : $request->all());
        $message = $delete ? 'Позиция удалена из журнала.' : 'Исправление опубликовано.';

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : redirect(app(QualityPositionsResource::class)->getIndexPageUrl())->with('quality_status', $message);
    }
}
