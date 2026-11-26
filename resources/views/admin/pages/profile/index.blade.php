@extends('admin.layouts.header')

@section('content')

<div class="container-fluid py-4">

    <div class="mb-4">
        <h1 class="text-2xl font-semibold">
            My Profile
        </h1>
        <p class="text-muted">
            View and update your personal details
        </p>
    </div>

    <div class="box custom-box">
        <div class="box-header">
            <div class="box-title">
                Profile Information
            </div>
        </div>

        <div class="box-body">

            @if(session('success'))
                <div class="alert alert-success mb-4" role="status">
                    {{ session('success') }}
                </div>
            @endif

            @if($errors->any())
                <div class="alert alert-danger mb-4" role="alert">
                    {{ $errors->first() }}
                </div>
            @endif

            <form
                method="POST"
                action="{{ route('account.profile.update') }}"
                enctype="multipart/form-data"
            >
                @csrf
                @method('PUT')

                <div class="flex items-center gap-4 mb-6">
                    <img
                        id="profile-image-preview"
                        src="{{ $profileUser->profile_image_path
                            ? \Illuminate\Support\Facades\Storage::disk('public')->url($profileUser->profile_image_path)
                            : asset('assets/admin/images/faces/9.jpg') }}"
                        alt="Profile photo"
                        class="rounded-full object-cover"
                        style="width:90px;height:90px;"
                    >

                    <div>
                        <label
                            for="profile_image"
                            class="ti-form-label"
                        >
                            Profile Image
                        </label>

                        <input
                            type="file"
                            id="profile_image"
                            name="profile_image"
                            class="ti-form-input"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        >

                        <small class="text-muted">
                            JPG, PNG or WebP. Maximum 2 MB.
                        </small>
                    </div>
                </div>

                <div class="grid grid-cols-12 gap-4">

                    <div class="col-span-12 md:col-span-6">
                        <label for="profile_name" class="ti-form-label">
                            Full Name
                        </label>

                        <input
                            id="profile_name"
                            type="text"
                            name="name"
                            class="ti-form-input"
                            value="{{ old('name', $profileUser->name) }}"
                            maxlength="255"
                            required
                        >
                    </div>

                    <div class="col-span-12 md:col-span-6">
                        <label for="profile_phone" class="ti-form-label">
                            Phone Number
                        </label>

                        <input
                            id="profile_phone"
                            type="tel"
                            name="contact_number"
                            class="ti-form-input"
                            value="{{ old('contact_number', $profileUser->contact_number) }}"
                            maxlength="30"
                        >
                    </div>

                    <div class="col-span-12 md:col-span-6">
                        <label for="profile_email" class="ti-form-label">
                            Email Address
                        </label>

                        <input
                            id="profile_email"
                            type="email"
                            class="ti-form-input"
                            value="{{ $profileUser->email }}"
                            readonly
                        >

                        <small class="text-muted">
                            Email cannot be changed here.
                        </small>
                    </div>

                    <div class="col-span-12 md:col-span-6">
                        <label for="profile_role" class="ti-form-label">
                            User Role
                        </label>

                        <input
                            id="profile_role"
                            type="text"
                            class="ti-form-input bg-gray-100 dark:bg-black/20 cursor-not-allowed"
                            value="{{ $profileUser->userType?->user_type ?? 'N/A' }}"
                            disabled
                            aria-label="Assigned user role"
                        >

                        <small class="text-muted">
                            Assigned by administrator.
                        </small>
                    </div>

                <div class="col-span-12">
                    <label for="profile_address" class="ti-form-label">
                        Home Address
                    </label>

                    <textarea
                        id="profile_address"
                        name="home_address"
                        class="ti-form-input"
                        rows="3"
                        maxlength="500"
                        placeholder="Enter your complete home address"
                    >{{ old('home_address', $profileUser->home_address) }}</textarea>

                    @error('home_address')
                        <small class="text-danger">{{ $message }}</small>
                    @enderror
                </div>
                </div>

                <div class="mt-6 flex justify-end">
                    <button
                        type="submit"
                        class="ti-btn ti-btn-primary-full"
                    >
                        <i class="ri-save-line"></i>
                        Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('profile_image');
    const preview = document.getElementById('profile-image-preview');

    if (!input || !preview) {
        return;
    }

    input.addEventListener('change', function () {
        const file = input.files && input.files[0];

        if (!file) {
            return;
        }

        if (
            !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)
            || file.size > 2 * 1024 * 1024
        ) {
            input.value = '';
            alert('Select a JPG, PNG or WebP image up to 2 MB.');
            return;
        }

        const reader = new FileReader();

        reader.onload = function (event) {
            preview.src = event.target.result;
        };

        reader.readAsDataURL(file);
    });
});
</script>
@endsection
