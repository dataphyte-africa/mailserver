<?php

namespace App\Services\Forms;

use App\Models\Organisation;
use App\Models\ProductForm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrimarySignupForm
{
    public function eligible(Organisation $organisation): Collection
    {
        return ProductForm::query()->where('organisation_id', $organisation->id)
            ->whereNull('product_id')->where('form_scope', 'organisation')
            ->where('mode', 'subscription')->where('status', 'published')->orderBy('name')->get();
    }

    public function recommended(Organisation $organisation, Collection $eligible): ?ProductForm
    {
        return $eligible->find($organisation->primary_signup_form_id)
            ?? ($eligible->count() === 1 ? $eligible->first() : null);
    }

    public function choose(Organisation $organisation, int $formId): void
    {
        DB::transaction(function () use ($organisation, $formId) {
            $locked = Organisation::lockForUpdate()->findOrFail($organisation->id);
            if (! $this->eligible($locked)->find($formId)) {
                throw ValidationException::withMessages(['form_id' => 'Choose a published signup form belonging to this organisation.']);
            }
            $locked->primary_signup_form_id = $formId;
            $locked->save();
        });
    }

    public function publishOrUpdate(Organisation $organisation, callable $save): ProductForm
    {
        return DB::transaction(function () use ($organisation, $save) {
            $locked = Organisation::lockForUpdate()->findOrFail($organisation->id);
            // Preserve a sole existing form when publishing the next one.
            $locked->primary_signup_form_id = $this->recommended($locked, $this->eligible($locked))?->id;
            $form = $save();
            $locked->primary_signup_form_id = $this->recommended($locked, $this->eligible($locked))?->id;
            if ($locked->isDirty('primary_signup_form_id')) {
                $locked->save();
            }

            return $form;
        });
    }
}
