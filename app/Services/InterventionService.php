<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Intervention;
use App\Models\InterventionAttachment;
use App\Models\InterventionMessage;
use App\Models\InterventionStatus;
use App\Models\InterventionStatusTransition;
use App\Models\InterventionType;
use App\Models\PortalAccount;
use App\Models\Prospect;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * After-sales interventions. Types, statuses, transitions and priorities are rows
 * (configurable); this service only enforces the rules that are always true:
 * ownership, source/visibility separation and "transitions must be configured".
 */
class InterventionService
{
    /**
     * @param  array{intervention_type_id: int, product_id: int, title: string, description: string}  $data
     */
    public function createFromCustomer(PortalAccount $account, array $data): Intervention
    {
        $prospect = $this->customerOf($account);
        $type = $this->activeType((int) $data['intervention_type_id'], ['customer', 'both']);

        $owns = $prospect->products()->where('products.id', $data['product_id'])->whereNotNull('prospect_products.purchased_at')->exists();
        if (! $owns) {
            throw new BusinessRuleException('You can only report an issue for a product linked to your account.', 'PRODUCT_NOT_OWNED', ['product_id' => ['This product is not linked to your account.']], 403);
        }

        return DB::transaction(function () use ($account, $prospect, $type, $data) {
            $intervention = Intervention::query()->create([
                'reference' => $this->reference(), 'source' => 'customer', 'intervention_type_id' => $type->id,
                'intervention_status_id' => $this->initialStatus()->id, 'prospect_id' => $prospect->id,
                'portal_account_id' => $account->id, 'product_id' => $data['product_id'],
                'title' => $data['title'], 'description' => $data['description'],
            ]);
            $intervention->customers()->attach($prospect->id);

            return $intervention;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createFromEmployee(array $data, ?string $by): Intervention
    {
        $type = $this->activeType((int) $data['intervention_type_id'], ['employee', 'both']);
        $customerIds = array_values(array_unique(array_map('intval', $data['customer_ids'] ?? [])));
        $published = (bool) ($data['is_published'] ?? false);
        $chat = $this->chatAllowed((bool) ($data['allow_customer_chat'] ?? false), count($customerIds));

        return DB::transaction(function () use ($data, $type, $customerIds, $by, $published, $chat) {
            $intervention = Intervention::query()->create([
                'reference' => $this->reference(), 'source' => 'employee', 'intervention_type_id' => $type->id,
                'intervention_status_id' => $this->initialStatus()->id,
                'intervention_priority_id' => $data['intervention_priority_id'] ?? null,
                'prospect_id' => count($customerIds) === 1 ? $customerIds[0] : null,
                'product_id' => $data['product_id'] ?? null, 'title' => $data['title'], 'description' => $data['description'],
                'assigned_employee' => $data['assigned_employee'] ?? $by, 'scheduled_at' => $data['scheduled_at'] ?? null,
                ...(isset($data['assigned_to_id']) ? ['assigned_to_id' => (int) $data['assigned_to_id']] : []),
                'is_published' => $published, 'published_at' => $published ? now() : null,
                'allow_customer_chat' => $chat, 'customer_resolution' => $data['customer_resolution'] ?? null,
            ]);
            $intervention->customers()->sync($customerIds);
            $this->saveConsultation($intervention, $data);

            return $intervention;
        });
    }

    /**
     * Staff edit (PATCH): fields, visibility and chat switch, consultation. Chat stays off for group interventions.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateFromEmployee(Intervention $intervention, array $data): Intervention
    {
        return DB::transaction(function () use ($intervention, $data) {
            $locked = Intervention::query()->lockForUpdate()->findOrFail($intervention->id);
            $fields = array_intersect_key($data, array_flip(['intervention_priority_id', 'assigned_employee', 'assigned_to_id', 'scheduled_at', 'title', 'customer_resolution']));

            if ((array_key_exists('is_published', $data) || array_key_exists('allow_customer_chat', $data)) && $locked->source !== 'employee') {
                throw new BusinessRuleException('Visibility and chat settings only apply to employee interventions.', 'NOT_EMPLOYEE_INTERVENTION', [], 422);
            }
            if (array_key_exists('is_published', $data)) {
                $published = (bool) $data['is_published'];
                $fields['is_published'] = $published;
                if ($published && ! $locked->is_published) {
                    $fields['published_at'] = now();
                }
            }
            if (array_key_exists('allow_customer_chat', $data)) {
                $fields['allow_customer_chat'] = $this->chatAllowed((bool) $data['allow_customer_chat'], $this->customerCount($locked));
            }

            $locked->update($fields);
            $this->saveConsultation($locked, $data);

            return $locked;
        });
    }

    /** Customers can act on an employee intervention only when it is published with client chat enabled. */
    public function customerCanChat(Intervention $intervention): bool
    {
        return $intervention->source !== 'employee' || ($intervention->is_published && $intervention->allow_customer_chat);
    }

    /** Rejects customer actions on employee interventions without client chat. */
    public function assertCustomerChat(Intervention $intervention): void
    {
        if (! $this->customerCanChat($intervention)) {
            throw new BusinessRuleException('Replies are not enabled for this intervention.', 'CUSTOMER_CHAT_DISABLED', [], 403);
        }
    }

    /** Group (multi-client) chats are refused to keep companies apart. */
    private function chatAllowed(bool $requested, int $customerCount): bool
    {
        if ($requested && $customerCount > 1) {
            throw new BusinessRuleException(
                'Client chat cannot be enabled when several customers are linked.', 'GROUP_CHAT_FORBIDDEN',
                ['allow_customer_chat' => ['Client chat cannot be enabled when several customers are linked.']], 422,
            );
        }

        return $requested;
    }

    private function customerCount(Intervention $intervention): int
    {
        return max($intervention->customers()->count(), $intervention->prospect_id ? 1 : 0);
    }

    /** Moves along a configured transition. Customers may only use customer_allowed ones. */
    public function transition(Intervention $intervention, int $toStatusId, string $actor, ?string $actorName = null, ?string $customerMessage = null, ?int $accountId = null): Intervention
    {
        return DB::transaction(function () use ($intervention, $toStatusId, $actor, $actorName, $customerMessage, $accountId) {
            $locked = Intervention::query()->lockForUpdate()->findOrFail($intervention->id);
            $target = InterventionStatus::query()->findOrFail($toStatusId);

            if ($actor === 'customer' && InterventionStatus::query()->whereKey($locked->intervention_status_id)->value('is_closed')) {
                throw new BusinessRuleException('This intervention is closed. Only an employee can reopen it.', 'INTERVENTION_CLOSED', [], 422);
            }

            $rule = InterventionStatusTransition::query()->where('is_active', true)
                ->where('from_status_id', $locked->intervention_status_id)->where('to_status_id', $target->id)->first();

            if (! $rule || ! $target->is_active || ($actor === 'customer' && ! $rule->customer_allowed)) {
                throw new BusinessRuleException('This status change is not allowed.', 'INVALID_STATUS_TRANSITION', ['status' => ['This status change is not allowed.']], 422);
            }

            $fromStatusId = $locked->intervention_status_id;

            $locked->update([
                'intervention_status_id' => $target->id,
                'closed_at' => $target->is_closed ? now() : null,
            ]);

            $this->recordStatusEvent($locked, InterventionMessage::KIND_STATUS_CHANGE, $actor, $actorName, $fromStatusId, $target->id, $customerMessage, $actor === 'customer' ? $accountId : null);

            return $locked;
        });
    }

    /**
     * Stores the optional consultation note and/or the reusable detail topics (replaces the set when detail_ids is given).
     *
     * @param  array<string, mixed>  $data
     */
    public function saveConsultation(Intervention $intervention, array $data): Intervention
    {
        if (array_key_exists('consultation_note', $data)) {
            $note = is_string($data['consultation_note']) ? trim($data['consultation_note']) : null;
            $intervention->update(['consultation_note' => $note === '' ? null : $note]);
        }
        if (array_key_exists('detail_ids', $data)) {
            $intervention->details()->sync(array_values(array_unique(array_map('intval', (array) $data['detail_ids']))));
        }

        return $intervention;
    }

    /**
     * Replies are refused once the intervention reached a closing status, unless they are internal notes.
     */
    public function assertAcceptsReplies(Intervention $intervention, string $authorType, string $visibility = 'customer'): void
    {
        $intervention->loadMissing('status');

        if ($intervention->isClosed() && ($authorType === 'customer' || $visibility === 'customer')) {
            throw new BusinessRuleException('This intervention is closed. New replies are disabled.', 'INTERVENTION_CLOSED', [], 422);
        }
    }

    /**
     * @param  'customer'|'internal'  $visibility
     * @param  list<UploadedFile>  $files  stored privately and linked to the reply
     */
    public function addMessage(Intervention $intervention, string $authorType, ?string $authorName, string $visibility, string $body, array $files = [], ?int $accountId = null, bool $hotfix = false): InterventionMessage
    {
        $this->assertAcceptsReplies($intervention, $authorType, $visibility);

        return DB::transaction(function () use ($intervention, $authorType, $authorName, $visibility, $body, $files, $accountId, $hotfix) {
            $message = InterventionMessage::query()->create([
                'intervention_id' => $intervention->id, 'author_type' => $authorType, 'author_name' => $authorName,
                'portal_account_id' => $authorType === 'customer' ? $accountId : null,
                'visibility' => $visibility, 'body' => $body,
            ]);

            foreach ($files as $file) {
                $this->storeAttachment($intervention, $file, $visibility, $authorType, $authorName, $message->id, $hotfix && $visibility === 'customer');
            }

            // A customer answering a request for information moves it on through the configured customer transition.
            if ($authorType === 'customer') {
                $current = InterventionStatus::query()->find($intervention->intervention_status_id);
                if ($current?->awaits_customer) {
                    $rule = InterventionStatusTransition::query()->where('is_active', true)->where('customer_allowed', true)
                        ->where('from_status_id', $current->id)->first();
                    if ($rule) {
                        $this->transition($intervention, $rule->to_status_id, 'customer', $authorName, null, $accountId);
                    }
                }
            }

            return $message;
        });
    }

    /** Stores one uploaded file on the configured private disk and records it. */
    public function storeAttachment(Intervention $intervention, UploadedFile $file, string $visibility, string $uploaderType, ?string $uploaderName, ?int $messageId = null, bool $hotfix = false): InterventionAttachment
    {
        $path = $file->store('intervention-attachments/'.$intervention->id, ['disk' => $this->disk()]);

        return InterventionAttachment::query()->create([
            'intervention_id' => $intervention->id, 'message_id' => $messageId, 'visibility' => $visibility, 'is_hotfix' => $hotfix,
            'uploaded_by_type' => $uploaderType, 'uploaded_by_name' => $uploaderName, 'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime' => (string) $file->getMimeType(), 'size' => (int) $file->getSize(),
        ]);
    }

    public function disk(): ?string
    {
        return config('crm.uploads.disk');
    }

    /**
     * Employees reopen a closed intervention. It goes back to the status it had before it was closed
     * (or the initial status), or to $statusId when given; it must be an open, active status.
     */
    public function reopen(Intervention $intervention, ?string $actorName, ?int $statusId = null, ?string $note = null): Intervention
    {
        return DB::transaction(function () use ($intervention, $actorName, $statusId, $note) {
            $locked = Intervention::query()->with('status')->lockForUpdate()->findOrFail($intervention->id);

            if (! $locked->isClosed()) {
                throw new BusinessRuleException('Only a closed intervention can be reopened.', 'INTERVENTION_NOT_CLOSED', [], 422);
            }

            $target = $statusId ? InterventionStatus::query()->find($statusId) : $this->statusBeforeClosing($locked);

            if (! $target || ! $target->is_active || $target->is_closed) {
                throw new BusinessRuleException('Choose an active status that keeps the intervention open.', 'INVALID_REOPEN_STATUS', ['status_id' => ['This status cannot be used to reopen.']], 422);
            }

            $fromStatusId = $locked->intervention_status_id;
            $locked->update(['intervention_status_id' => $target->id, 'closed_at' => null]);
            $this->recordStatusEvent($locked, InterventionMessage::KIND_REOPENED, 'employee', $actorName, $fromStatusId, $target->id, $note, null);

            return $locked;
        });
    }

    private function statusBeforeClosing(Intervention $intervention): InterventionStatus
    {
        $previous = InterventionMessage::query()->where('intervention_id', $intervention->id)
            ->where('kind', InterventionMessage::KIND_STATUS_CHANGE)->where('status_id', $intervention->intervention_status_id)
            ->latest('id')->value('from_status_id');

        $status = $previous ? InterventionStatus::query()->find($previous) : null;

        return $status && $status->is_active && ! $status->is_closed ? $status : $this->initialStatus();
    }

    /** One inline timeline entry: who changed the status, from what, to what (and when = created_at). */
    private function recordStatusEvent(Intervention $intervention, string $kind, string $actorType, ?string $actorName, ?int $fromStatusId, int $toStatusId, ?string $note, ?int $accountId): InterventionMessage
    {
        return InterventionMessage::query()->create([
            'intervention_id' => $intervention->id, 'kind' => $kind, 'author_type' => $actorType, 'author_name' => $actorName,
            'portal_account_id' => $accountId, 'visibility' => 'customer', 'body' => $note ?? '',
            'from_status_id' => $fromStatusId, 'status_id' => $toStatusId,
        ]);
    }

    public function publish(Intervention $intervention, string $customerResolution): Intervention
    {
        if ($intervention->source !== 'employee') {
            throw new BusinessRuleException('Only employee-originated work is published as an update.', 'NOT_PUBLISHABLE', [], 422);
        }

        $intervention->update(['is_published' => true, 'published_at' => now(), 'customer_resolution' => $customerResolution]);

        return $intervention;
    }

    public function unpublish(Intervention $intervention): Intervention
    {
        $intervention->update(['is_published' => false]);

        return $intervention;
    }

    private function customerOf(PortalAccount $account): Prospect
    {
        if (! $account->prospect_id) {
            throw new BusinessRuleException('Your account has no customer record yet.', 'NO_CUSTOMER', [], 403);
        }

        return Prospect::query()->findOrFail($account->prospect_id);
    }

    /** @param list<string> $sources */
    private function activeType(int $id, array $sources): InterventionType
    {
        $type = InterventionType::query()->find($id);

        if (! $type || ! $type->is_active || ! in_array($type->source, $sources, true)) {
            throw new BusinessRuleException('This intervention type is not available.', 'TYPE_UNAVAILABLE', ['intervention_type_id' => ['This type is not available.']], 422);
        }

        return $type;
    }

    private function initialStatus(): InterventionStatus
    {
        return InterventionStatus::query()->where('is_initial', true)->where('is_active', true)->orderBy('sort_order')->first()
            ?? throw new BusinessRuleException('No initial intervention status is configured.', 'NO_INITIAL_STATUS', [], 422);
    }

    private function reference(): string
    {
        do {
            $reference = 'INT-'.strtoupper(Str::random(8));
        } while (Intervention::query()->where('reference', $reference)->exists());

        return $reference;
    }
}
