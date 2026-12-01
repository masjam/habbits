<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /**
     * Ambil detail profil pengguna saat ini.
     */
    public function show(Request $request)
    {
        return response()->json([
            'success' => true,
            'message' => 'Data profil berhasil diambil.',
            'data' => [
                'user' => new UserResource($request->user()),
            ],
        ]);
    }

    /**
     * Update profil pengguna via API (termasuk avatar).
     */
    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'min:10', 'max:14'],
            'personal_target' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'avatar' => ['nullable'],
        ]);

        $user = Auth::user();
        $user->fill([
            'name' => $validated['name'],
            'phone' => $validated['phone'] ?? null,
            'personal_target' => $validated['personal_target'] ?? null,
        ]);

        if ($request->hasFile('avatar')) {
            $request->validate([
                'avatar' => ['image', 'mimes:jpeg,png,jpg,gif,webp', 'max:2048'],
            ]);

            $this->deleteOldAvatarFile($user->avatar);
            $user->avatar = $request->file('avatar')->store('avatars', 'public');
        } elseif ($request->filled('avatar') && is_string($validated['avatar'])) {
            $avatarStr = (string) $validated['avatar'];
            $isDicebear = (bool) preg_match('/^https:\/\/api\.dicebear\.com\/[a-zA-Z0-9\.\/\?=&,_\-]+$/', $avatarStr);
            $isLocalPreset = (bool) preg_match('/^\/?img\/[a-zA-Z0-9_\-\/]+\.(png|jpg|jpeg|webp)$/i', $avatarStr);

            if (!$isDicebear && !$isLocalPreset) {
                throw ValidationException::withMessages([
                    'avatar' => ['Avatar bawaan yang dipilih tidak valid atau tidak diizinkan.'],
                ]);
            }

            if ($user->avatar && $user->avatar !== $avatarStr) {
                $this->deleteOldAvatarFile($user->avatar);
            }

            $user->avatar = $avatarStr;
        }

        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Profil berhasil diperbarui.',
            'data' => [
                'user' => new UserResource($user->fresh()),
            ],
        ]);
    }

    /**
     * Update password pengguna via API.
     */
    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diperbarui.',
        ]);
    }

    private function deleteOldAvatarFile(?string $path): void
    {
        if (empty($path) || !str_starts_with($path, 'avatars/') || str_contains($path, '..')) {
            return;
        }

        if (Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
