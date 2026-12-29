<?php

namespace App\Services\Forms;

use App\Models\ProductForm;
use App\Models\ProductFormSubmission;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HostedFormFunnel
{
    public function view(ProductForm $form): ?string
    {
        $token = (string) Str::uuid();
        try {
            DB::table('hosted_form_visits')->insert([
                'id' => $token, 'product_form_id' => $form->id,
                'organisation_id' => $form->organisation_id, 'product_id' => $form->product_id,
                'viewed_at' => now(),
            ]);
        } catch (QueryException $exception) {
            report($exception);

            return null;
        }

        return $token;
    }

    public function start(ProductForm $form, mixed $token): void
    {
        $this->advance($form, $token, ['started' => true]);
    }

    public function complete(ProductForm $form, mixed $token, ProductFormSubmission $submission): void
    {
        $checkbox = collect($form->field_definitions)->contains(fn ($field) =>
            $field['handle'] === 'consent' && $field['type'] === 'checkbox');
        $this->advance($form, $token, [
            'started' => true, 'submitted' => true,
            'consent_selected' => $checkbox ? filter_var($submission->payload['consent'] ?? false, FILTER_VALIDATE_BOOLEAN) : null,
        ]);
    }

    private function advance(ProductForm $form, mixed $token, array $changes): void
    {
        if (! is_string($token) || ! Str::isUuid($token)) {
            return;
        }

        try {
            $this->visits($form)->where('id', $token)->where('viewed_at', '>=', now()->subDay())
                ->where('submitted', false)->update($changes);
        } catch (QueryException $exception) {
            report($exception);
        }
    }

    private function visits(ProductForm $form): Builder
    {
        return DB::table('hosted_form_visits')->where('product_form_id', $form->id)
            ->where('organisation_id', $form->organisation_id)->where('product_id', $form->product_id);
    }

    /** Called after the CP submissions controller has authorised the current form and workspace. */
    public function lastThirtyDays(ProductForm $form): array
    {
        $row = $this->visits($form)->whereBetween('viewed_at', [now()->subDays(30), now()])
            ->selectRaw('COUNT(*) AS views, COUNT(CASE WHEN started THEN 1 END) AS starts,
                COUNT(CASE WHEN submitted THEN 1 END) AS submissions, COUNT(consent_selected) AS consent_offered,
                COUNT(CASE WHEN consent_selected THEN 1 END) AS consent_selected')->first();

        return array_map('intval', (array) $row);
    }
}
