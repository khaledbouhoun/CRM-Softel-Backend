<?php

namespace App\Http\Controllers\Api\Portal;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PortalAttachmentRequest;
use App\Http\Requests\Api\V1\PortalInterventionRequest;
use App\Http\Requests\Api\V1\PortalMessageRequest;
use App\Http\Requests\Api\V1\PortalTransitionRequest;
use App\Http\Resources\Api\V1\PortalPresenter;
use App\Http\Responses\ApiResponse;
use App\Models\Intervention;
use App\Models\InterventionAttachment;
use App\Models\InterventionMessage;
use App\Models\InterventionStatus;
use App\Models\InterventionStatusTransition;
use App\Models\InterventionType;
use App\Models\PortalAccount;
use App\Services\AttachmentResponder;
use App\Services\BillingService;
use App\Services\InterventionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The customer's interventions: requests it raised itself, plus employee interventions published to it
 * (directly or as one of the linked customers). Customer actions on employee ones need allow_customer_chat.
 */
class PortalInterventionController extends Controller
{
    private const WITH = ['type', 'status', 'product', 'messages.status', 'messages.fromStatus', 'messages.account', 'messages.attachments', 'attachments'];

    public function __construct(private readonly InterventionService $interventions, private readonly BillingService $billing) {}

    private function account(Request $request): PortalAccount
    {
        return $request->attributes->get('portal_account');
    }

    private function own(Request $request, int $id): Intervention
    {
        return $this->visible($request)->with(self::WITH)->findOrFail($id);
    }

    /** (customer AND own) OR (employee AND published AND (direct OR linked customer)). */
    private function visible(Request $request): Builder
    {
        $prospectId = (int) ($this->account($request)->prospect_id ?? 0);

        return Intervention::query()->where(function ($q) use ($prospectId) {
            $q->where(fn ($c) => $c->where('source', 'customer')->where('prospect_id', $prospectId))
                ->orWhere(fn ($e) => $e->where('source', 'employee')->where('is_published', true)
                    ->where(fn ($w) => $w->where('prospect_id', $prospectId)
                        ->orWhereHas('customers', fn ($c) => $c->where('prospects.id', $prospectId))));
        });
    }

    public function options(): JsonResponse
    {
        $types = InterventionType::query()->where('is_active', true)->whereIn('source', ['customer', 'both'])->orderBy('sort_order')->get()
            ->map(fn ($t) => ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'color' => $t->color])->all();

        return ApiResponse::success(['types' => $types], 'Options retrieved successfully.');
    }

    public function index(Request $request): JsonResponse
    {
        $items = $this->visible($request)->with(['type', 'status', 'product'])->latest('id')->get();

        return ApiResponse::success($items->map(fn ($i) => PortalPresenter::intervention($i))->all(), 'Requests retrieved successfully.', 200, ['total' => $items->count()]);
    }

    public function store(PortalInterventionRequest $request): JsonResponse
    {
        $created = $this->interventions->createFromCustomer($this->account($request), $request->validated());

        return ApiResponse::created(PortalPresenter::intervention($this->own($request, $created->id), true), 'Your request was sent.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return ApiResponse::success(PortalPresenter::intervention($this->own($request, $id), true), 'Request retrieved successfully.');
    }

    public function message(PortalMessageRequest $request, int $id): JsonResponse
    {
        $intervention = $this->own($request, $id);
        $this->interventions->assertCustomerChat($intervention);
        $this->interventions->addMessage($intervention, 'customer', $this->account($request)->name, 'customer', (string) $request->validated('body'), array_filter([$request->file('file')]), $this->account($request)->id);

        return ApiResponse::success(PortalPresenter::intervention($this->own($request, $id), true), 'Message sent.');
    }

    /** Customer-allowed transitions only (e.g. reopening a delivered fix). */
    public function transition(PortalTransitionRequest $request, int $id): JsonResponse
    {
        $intervention = $this->own($request, $id);
        $this->interventions->assertCustomerChat($intervention);
        $this->interventions->transition($intervention, (int) $request->validated('status_id'), 'customer', $this->account($request)->name, $request->validated('message'), $this->account($request)->id);

        return ApiResponse::success(PortalPresenter::intervention($this->own($request, $id), true), 'Request updated.');
    }

    public function attach(PortalAttachmentRequest $request, int $id): JsonResponse
    {
        $intervention = $this->own($request, $id);
        $this->interventions->assertCustomerChat($intervention);
        $this->interventions->assertAcceptsReplies($intervention, 'customer');
        $account = $this->account($request);

        // The file is posted as a customer message so it shows up inside the conversation (staff chat included), and
        // stays listed with the request's files. Unlike a text reply this does not move the request to another status.
        DB::transaction(function () use ($request, $intervention, $account): void {
            $message = InterventionMessage::query()->create([
                'intervention_id' => $intervention->id, 'author_type' => 'customer', 'author_name' => $account->name,
                'portal_account_id' => $account->id, 'visibility' => 'customer', 'body' => '',
            ]);
            $this->interventions->storeAttachment($intervention, $request->file('file'), 'customer', 'customer', $account->name, $message->id);
        });

        return ApiResponse::created(PortalPresenter::intervention($this->own($request, $id), true), 'File uploaded.');
    }

    /** Private hotfix patches are part of the maintenance plan: an expired plan no longer unlocks them. */
    private function assertHotfixAllowed(Request $request, InterventionAttachment $attachment): void
    {
        if (! $attachment->is_hotfix) {
            return;
        }

        $plan = $this->billing->maintenance((int) $this->account($request)->prospect_id);
        if ($plan && ! $plan->isActive()) {
            throw new BusinessRuleException('Renew your maintenance plan to download this hotfix.', 'MAINTENANCE_REQUIRED', [], 403);
        }
    }

    public function download(Request $request, int $id, int $attachmentId): StreamedResponse
    {
        $intervention = $this->own($request, $id);
        $attachment = $intervention->attachments->where('visibility', 'customer')->firstWhere('id', $attachmentId);
        abort_if($attachment === null, 404);
        $this->assertHotfixAllowed($request, $attachment);

        return AttachmentResponder::download($attachment, $this->interventions->disk());
    }

    /** Inline preview for images and PDFs; other files are downloaded instead. */
    public function preview(Request $request, int $id, int $attachmentId): StreamedResponse
    {
        $intervention = $this->own($request, $id);
        $attachment = $intervention->attachments->where('visibility', 'customer')->firstWhere('id', $attachmentId);
        abort_if($attachment === null, 404);
        $this->assertHotfixAllowed($request, $attachment);

        return AttachmentResponder::preview($attachment, $this->interventions->disk());
    }

    /** Statuses a customer may move to from the current one (drives the "reopen" button). */
    public function allowedTransitions(Request $request, int $id): JsonResponse
    {
        $intervention = $this->own($request, $id);
        if (! $this->interventions->customerCanChat($intervention)) {
            return ApiResponse::success([], 'Transitions retrieved successfully.');
        }
        $ids = InterventionStatusTransition::query()->where('is_active', true)->where('customer_allowed', true)
            ->where('from_status_id', $intervention->intervention_status_id)->pluck('to_status_id');
        $items = InterventionStatus::query()->whereIn('id', $ids)->where('is_active', true)->get()
            ->map(fn ($s) => ['id' => $s->id, 'label' => $s->customer_label])->all();

        return ApiResponse::success($items, 'Transitions retrieved successfully.');
    }
}
