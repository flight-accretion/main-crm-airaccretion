# Proposal (not applied): keep the completed-ride status change to Super Admin only

Status: **approved and applied (2026-12-28).** The owner confirmed the rule (Super Admin only; Owner and other roles unchanged). The correction below was applied to `app/Services/LeadStatusTransitionService.php`, keeping the owner's other edits. The existing Wave2 test is unchanged and passes. The new test `test_only_an_actual_super_admin_changes_a_completed_ride_status_and_only_with_a_reason` covers both cases: with a reason (200) and without one (422).

## Evidence

- Failing test: `Tests\Feature\Wave2LeadStatusPostgresAcceptanceTest::test_owner_status_shortcut_stays_field_scoped_and_standard_followup_is_available`, line 76. An **Owner** posts status 1 for a lead whose ride is completed (status 5), with a note. The test expects 422 and gets 200.
- Committed code (HEAD), `UserType::authorizationRole()`: `return $role === self::OWNER ? self::SUPER_ADMIN : $role;`. Owner is authorised as Super Admin everywhere `authorizationRole()` is used.
- The uncommitted change tests `$user->authorizationRole() === UserType::SUPER_ADMIN` in:
  - `assertManualTransition()`: the completed-ride block and the reason requirement;
  - `allowedManualStatuses()`: all statuses offered.

  Both branches therefore apply to Owners as well.
- Approved rules: "Super Admin can change status after Ride Completed with the required reason." and "Existing Owner and other role permissions must remain unchanged."
- Result: the change gives Owners the new Super Admin power. The test expectation (Owner: completed rides stay terminal) matches the approved rule. The test is correct, and the implementation is broader than approved.

## Targeted correction

Decide by the user's actual role, `$user->userType?->user_type`, only for the new completed-ride rule. Owner keeps the HEAD behaviour. Nothing else changes.

```php
// assertManualTransition(): replace both new conditions
$isActualSuperAdmin = $user->userType?->user_type === UserType::SUPER_ADMIN;

if ($hasCompletedRide && !$isActualSuperAdmin && !in_array($toStatus, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true)) {
    throw ValidationException::withMessages([
        'status' => 'A completed ride cannot change business status through a follow-up.',
    ]);
}

if ($hasCompletedRide && $isActualSuperAdmin && !in_array($toStatus, LeadFollowup::FOLLOWUP_ONLY_STATUSES, true) && trim((string) $note) === '') {
    throw ValidationException::withMessages([
        'notes' => 'A reason is required to change the status of a completed ride.',
    ]);
}
```

```php
// allowedManualStatuses(): actual Super Admin gets every status; Owner keeps the HEAD branch
if ($role === UserType::SUPER_ADMIN) {
    if ($user->userType?->user_type === UserType::SUPER_ADMIN) {
        return array_keys(LeadFollowup::statusLabels());
    }

    // Owner: unchanged from HEAD.
    $hasCompletedRide = $lead->leadFollowups()->where('status', LeadFollowup::STATUS_RIDE_COMPLETED)->exists();

    if ($this->displayedBusinessStatus($lead) === LeadFollowup::STATUS_RIDE_COMPLETED) {
        return LeadFollowup::FOLLOWUP_ONLY_STATUSES;
    }

    if ($hasCompletedRide) {
        return array_values(array_unique(array_merge(LeadFollowup::FOLLOWUP_ONLY_STATUSES, [LeadFollowup::STATUS_RIDE_COMPLETED])));
    }

    return array_keys(LeadFollowup::statusLabels());
}
```

## Tests after confirmation

1. The existing Wave2 test, unchanged.
2. A new test: an actual Super Admin changes a completed ride's status **with** a reason (200), and gets 422 **without** a reason.

If, instead, Owners should also have this power, the test expectation at line 76 is what would change. That is a business decision for the owner.
