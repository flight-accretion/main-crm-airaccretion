<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Models\UserType;
use App\Services\Auth\UserManagementAuthorizationService;
use Illuminate\View\View;
use Illuminate\Http\JsonResponse;

class UserTypeController extends Controller
{
    public function index()
    {
        $arrobjUserTypes = UserType::all();
        return response()->json($arrobjUserTypes);
    }

    public function create(Request $request)
    {
        $arrobjParentUserTypes = UserType::where('status', 1)->get();
        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $query = UserType::with('parent');

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('user_type', 'ilike', '%' . $search . '%')
                    ->orWhere('description', 'ilike', '%' . $search . '%')
                    ->orWhereHas('parent', function ($parentQuery) use ($search) {
                        $parentQuery->where('user_type', 'ilike', '%' . $search . '%');
                    });
            });
        }

        $arrobjUserTypes = $query->orderBy('created_at', 'desc')
            ->paginate($perPage)
            ->appends($request->query());
        return view('admin.pages.user-types.add-user-type', compact('arrobjParentUserTypes', 'arrobjUserTypes'));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_type' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|in:0,1',
            'parent_id' => 'nullable|uuid|exists:user_types,id',
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput()->with('error', 'Please correct the errors below.');
        }

        app(UserManagementAuthorizationService::class)->assertCanManageRoleDefinition($request->user(), $request->user_type);

        UserType::create([
            'id' => Str::uuid(),
            'user_type' => $request->user_type,
            'description' => $request->description,
            'status' => $request->status,
            'parent_id' => $request->parent_id,
        ]);
        app(\App\Services\MasterDataCacheService::class)->clear();
        return redirect()->route('admin.user-types.create')->with('success', 'User role created successfully.');
    }

    public function edit(Request $request, string $id)
    {
        if (!Str::isUuid($id)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid ID format.'
                ], 422);
            }

            return redirect()->back()->with('error', 'Invalid ID format.');
        }

        $objFollowUp = UserType::findOrFail($id);
        app(UserManagementAuthorizationService::class)->assertCanManageRoleDefinition($request->user(), $objFollowUp->user_type);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'userType' => $objFollowUp,
            ]);
        }

        $arrobjParentUserTypes = UserType::where('status', 1)->get();
        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $query = UserType::with('parent');

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('user_type', 'ilike', '%' . $search . '%')
                    ->orWhere('description', 'ilike', '%' . $search . '%')
                    ->orWhereHas('parent', function ($parentQuery) use ($search) {
                        $parentQuery->where('user_type', 'ilike', '%' . $search . '%');
                    });
            });
        }

        $arrobjUserTypes = $query->orderBy('created_at', 'desc')
            ->paginate($perPage)
            ->appends($request->query());

        return view('admin.pages.user-types.add-user-type', compact('objFollowUp', 'arrobjParentUserTypes', 'arrobjUserTypes'));
    }

    public function update(Request $request, string $id)
    {
        if (!Str::isUuid($id)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid ID format.'
                ], 422);
            }

            return back()->with('error', 'Invalid ID format.');
        }

        $validator = Validator::make($request->all(), [
            'user_type' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'status' => 'required|in:0,1',
            'parent_id' => 'nullable|uuid|exists:user_types,id',
        ]);

        if ($validator->fails()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                    'errors' => $validator->errors(),
                ], 422);
            }

            return back()->withErrors($validator)->withInput()->with('error', 'Validation failed.');
        }

        $objUserType = UserType::findOrFail($id);
        app(UserManagementAuthorizationService::class)->assertCanManageRoleDefinition(
            $request->user(), $objUserType->user_type, $request->user_type
        );
        $objUserType->update($request->only(['user_type', 'description', 'status', 'parent_id']));
        app(\App\Services\MasterDataCacheService::class)->clear();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'User role updated successfully.',
                'userType' => $objUserType,
            ]);
        }

        return redirect()->route('admin.user-types.create')->with('success', 'User role updated successfully.');
    }

    public function toggleStatus(string $id)
    {
        $objUserType = UserType::findOrFail($id);
        app(UserManagementAuthorizationService::class)->assertCanManageRoleDefinition(auth()->user(), $objUserType->user_type);
        $objUserType->status = $objUserType->status ? 0 : 1;
        $objUserType->save();
        app(\App\Services\MasterDataCacheService::class)->clear();

        return redirect()->back()->with('success', 'Status updated successfully.');
    }
}
