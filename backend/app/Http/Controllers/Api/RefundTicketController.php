<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Services\Notifications\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RefundTicketController extends Controller
{
    private const TRANSITIONS = [
        'customer' => [
            'open' => ['escalated', 'closed'],
            'in_review' => ['escalated', 'closed'],
            'resolved' => ['escalated', 'closed'],
            'declined' => ['escalated', 'closed'],
            'escalated' => ['closed'],
        ],
        'salon' => [
            'open' => ['in_review', 'resolved', 'declined'],
            'in_review' => ['resolved', 'declined'],
        ],
        'superadmin' => [
            'open' => ['in_review', 'resolved', 'declined', 'closed'],
            'in_review' => ['resolved', 'declined', 'closed'],
            'escalated' => ['resolved', 'declined', 'closed'],
            'resolved' => ['closed'],
            'declined' => ['closed'],
        ],
    ];

    private function role(Request $request): string
    {
        $role = match ($request->route()->getName()) {
            'refund.customer.index', 'refund.customer.show', 'refund.customer.store', 'refund.customer.reply' => 'customer',
            'refund.partner.index', 'refund.partner.show', 'refund.partner.reply' => 'salon',
            default => 'superadmin',
        };
        abort_unless(match ($role) {
            'customer' => $request->user()->role === 'customer',
            'salon' => $request->user()->role === 'admin',
            'superadmin' => $request->user()->role === 'superadmin',
        }, 403);

        return $role;
    }

    private function tickets(Request $request, string $role): Builder
    {
        $query = DB::table('refund_tickets as tickets')
            ->join('appointments', 'appointments.id', '=', 'tickets.appointment_id')
            ->join('salons', 'salons.id', '=', 'appointments.salon_id')
            ->leftJoin('users as customers', 'customers.id', '=', 'appointments.customer_id')
            ->select('tickets.*', 'salons.name as salon_name', 'customers.name as customer_name', 'appointments.appointment_date');

        return match ($role) {
            'customer' => $query->where('appointments.customer_id', $request->user()->id),
            'salon' => $query->where('salons.admin_id', $request->user()->id)
                ->where('salons.id', $request->route('salon_id')),
            'superadmin' => $query,
        };
    }

    public function index(Request $request)
    {
        $role = $this->role($request);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'in_review', 'escalated', 'resolved', 'declined', 'closed'])],
        ]);
        $query = $this->tickets($request, $role);
        if (!empty($filters['status'])) {
            $query->where('tickets.status', $filters['status']);
        }
        return response()->json($query->orderByDesc('tickets.updated_at')->orderBy('tickets.id')->paginate(25));
    }

    public function show(Request $request)
    {
        $role = $this->role($request);
        $filter = $role === 'customer' ? 'appointment_id' : 'id';
        $ticket = $this->tickets($request, $role)->where("tickets.$filter", $request->route('id'))->first();
        if ($role !== 'customer') {
            abort_if(!$ticket, 404);
        }
        return response()->json(['ticket' => $ticket ? $this->detail($ticket, $role) : null]);
    }

    public function store(Request $request, string $id)
    {
        $role = $this->role($request);
        $data = $request->validate(['message' => 'required|string|max:2000']);
        return DB::transaction(function () use ($request, $id, $data, $role) {
            $booking = DB::table('appointments')->where('id', $id)
                ->where('customer_id', $request->user()->id)->lockForUpdate()->first();
            abort_if(!$booking, 404);
            $ticket = $this->tickets($request, $role)->where('tickets.appointment_id', $id)->first();
            if ($ticket) {
                return response()->json(['ticket' => $this->detail($ticket, $role)]);
            }
            $ticketId = (string) Str::uuid();
            DB::table('refund_tickets')->insert([
                'id' => $ticketId, 'appointment_id' => $id, 'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->append($ticketId, $request->user()->id, $role, $data['message'], 'open');
            $this->notifyParticipants($id, $ticketId, $role, 'A customer opened a refund ticket.');
            $ticket = $this->tickets($request, $role)->where('tickets.id', $ticketId)->first();
            return response()->json(['ticket' => $this->detail($ticket, $role)], 201);
        });
    }

    public function reply(Request $request)
    {
        $role = $this->role($request);
        $data = $request->validate([
            'message' => 'required|string|max:2000',
            'status' => 'nullable|string|max:24',
        ]);
        return DB::transaction(function () use ($request, $role, $data) {
            $filter = $role === 'customer' ? 'appointment_id' : 'id';
            $ticket = $this->tickets($request, $role)->where("tickets.$filter", $request->route('id'))->lockForUpdate()->first();
            abort_if(!$ticket, 404);
            abort_if($ticket->status === 'closed', 409, 'This ticket is closed.');
            $status = $data['status'] ?? null;
            abort_if($status && !in_array($status, self::TRANSITIONS[$role][$ticket->status] ?? [], true),
                409, 'This status change is no longer available. Refresh the ticket.');

            $this->append($ticket->id, $request->user()->id, $role, $data['message'], $status);
            $ticket->status = $status ?? $ticket->status;
            $ticket->updated_at = now();
            DB::table('refund_tickets')->where('id', $ticket->id)->update([
                'status' => $ticket->status, 'updated_at' => $ticket->updated_at,
            ]);
            $this->notifyParticipants($ticket->appointment_id, $ticket->id, $role, 'There is an update in your refund ticket.');
            return response()->json(['ticket' => $this->detail($ticket, $role)]);
        });
    }

    private function append(string $id, string $authorId, string $role, string $message, ?string $status): void
    {
        DB::table('refund_ticket_messages')->insert([
            'refund_ticket_id' => $id, 'author_id' => $authorId, 'author_role' => $role,
            'body' => $message, 'status' => $status, 'created_at' => now(),
        ]);
    }

    private function notifyParticipants(string $appointmentId, string $ticketId, string $role, string $message): void
    {
        DB::afterCommit(function () use ($appointmentId, $ticketId, $role, $message) {
            try {
                $booking = Appointment::with('salon:id,admin_id')->find($appointmentId);
                if (!$booking) return;

                $notifications = app(NotificationService::class);
                $data = ['refund_ticket_id' => $ticketId, 'appointment_id' => $appointmentId, 'salon_id' => $booking->salon_id];
                if ($role !== 'customer') {
                    $notifications->send($booking->customer_id, 'refund_ticket', 'Refund ticket updated', $message, $data, appointment: $booking);
                }
                if ($role !== 'salon') {
                    $notifications->send($booking->salon?->admin_id, 'refund_ticket', 'Refund ticket updated', $message, $data, appointment: $booking);
                }
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }

    private function detail(object $ticket, string $role): object
    {
        $ticket->allowed_statuses = self::TRANSITIONS[$role][$ticket->status] ?? [];
        $ticket->messages = DB::table('refund_ticket_messages')->where('refund_ticket_id', $ticket->id)
            ->orderBy('id')->get(['id', 'author_role', 'body', 'status', 'created_at']);
        $ticket->payment_refunds = DB::table('payment_refunds')->where('appointment_id', $ticket->appointment_id)
            ->orderByDesc('created_at')->get(['amount', 'status', 'processed_at']);

        return $ticket;
    }
}
