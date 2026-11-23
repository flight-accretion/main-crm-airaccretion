<?php

namespace App\Services;

use App\Models\EmailLeadLog;
use App\Models\Lead;
use App\Models\LeadFollowup;
use Illuminate\Support\Str;

class EmailLeadFollowupService
{
    public function createIfNeeded(
        Lead $lead,
        EmailLeadLog $emailLog,
        bool $allowUnassigned = false
    ): void {
        if (
            !empty(
                $emailLog->followup_created_at
            )
        ) {
            $this->attachRepresentativeToOpenFollowup(
                $lead
            );

            return;
        }

        if (
            empty(
                $lead->representative_user_id
            )
            && !$allowUnassigned
        ) {
            return;
        }

        LeadFollowup::create([
            'id' =>
                (string) Str::uuid(),

            'lead_id' =>
                $lead->id,

            /*
             * "Today's follow-up"
             */
            'next_followup_date' =>
                now(),

            'followup_note' =>
                $this->buildNote(
                    $emailLog
                ),

            'followed_by' =>
                $lead->representative_user_id ?: null,

            /*
             * Active
             */
            'status' => app(LeadStatusTransitionService::class)
    ->statusForIncomingActivity($lead),
        ]);

        $emailLog->followup_created_at =
            now();

        $emailLog->save();
    }

    private function attachRepresentativeToOpenFollowup(
        Lead $lead
    ): void {
        if (empty($lead->representative_user_id)) {
            return;
        }

        $followup = $lead
            ->leadFollowups()
            ->whereNull('followed_by')
            ->whereNotNull('next_followup_date')
            ->whereNotIn('status', [2, 5])
            ->orderByDesc('created_at')
            ->first();

        if (!$followup) {
            return;
        }

        $followup->followed_by =
            $lead->representative_user_id;
        $followup->save();
    }

    private function buildNote(
        EmailLeadLog $emailLog
    ): string {
        $sourceLabel =
            $emailLog->source_type === 'website_form'
                ? 'Website Form'
                : 'Email';

        $parts = [
            'Lead received automatically from '
            . $sourceLabel
            . '.',
        ];

        if ($emailLog->subject) {
            $parts[] =
                'Subject: '
                . $emailLog->subject;
        }

        if ($emailLog->customer_name) {
            $parts[] =
                'Name: '
                . $emailLog->customer_name;
        }

        if ($emailLog->customer_phone) {
            $parts[] =
                'Phone: '
                . $emailLog->customer_phone;
        }

        if ($emailLog->service_name) {
            $parts[] =
                'Service: '
                . $emailLog->service_name;
        }

        if ($emailLog->departure_date) {
            $parts[] =
                'Departure Date: '
                . $emailLog
                    ->departure_date
                    ->format('Y-m-d');
        }

        if ($emailLog->departure_time) {
            $parts[] =
                'Departure Time: '
                . $emailLog->departure_time;
        }

        if ($emailLog->passenger_count) {
            $parts[] =
                'Passenger: '
                . $emailLog->passenger_count;
        }

        /*
         * User requirement:
         * complete email message in follow-up note.
         */
        if ($emailLog->email_body) {
            $parts[] = '';
            $parts[] =
                $emailLog->source_type === 'website_form'
                    ? 'Website Form Data:'
                    : 'Email Message:';
            $parts[] =
                trim(
                    $emailLog->email_body
                );
        }

        return implode(
            PHP_EOL,
            $parts
        );
    }
}
