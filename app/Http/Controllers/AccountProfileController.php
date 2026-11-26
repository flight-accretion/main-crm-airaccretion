<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AccountProfileController extends Controller
{
   
public function show(Request $request)
{
    $profileUser = $request->user()
        ->fresh()
        ->load('userType');

    return view('admin.pages.profile.index', [
        'profileUser' => $profileUser,
    ]);
}

    public function update(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],

            'contact_number' => [
                'nullable',
                'string',
                'max:30',
            ],
            'home_address' => [
            'nullable',
            'string',
            'max:500',
           ],

            'profile_image' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
            ],
        ]);

        
       
        $updates = [
            'name' => trim($data['name']),
            'contact_number' => $data['contact_number'] ?? null,
            'home_address' => trim((string) ($data['home_address'] ?? '')) ?: null,
        ];

        $oldImagePath = $user->profile_image_path;
        $newImagePath = null;

        if ($request->hasFile('profile_image')) {
            $newImagePath = $request
                ->file('profile_image')
                ->store('profile-images', 'public');

            if (!$newImagePath) {
                return back()
                    ->withErrors([
                        'profile_image' => 'Unable to save profile image.',
                    ])
                    ->withInput();
            }

            $updates['profile_image_path'] = $newImagePath;
        }

        try {
            $user->update($updates);
        } catch (\Throwable $exception) {
            if ($newImagePath) {
                Storage::disk('public')->delete($newImagePath);
            }

            throw $exception;
        }

        if (
            $newImagePath
            && $oldImagePath
            && str_starts_with($oldImagePath, 'profile-images/')
        ) {
            try {
                Storage::disk('public')->delete($oldImagePath);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return redirect()
            ->route('account.profile')
            ->with('success', 'Profile updated successfully.');
    }
}
