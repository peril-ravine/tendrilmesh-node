<?php

declare(strict_types=1);

namespace Trellis\Node\Api;

use Trellis\Node\Content\ContentStore;
use Trellis\Node\Mail\Mailer;
use Trellis\Node\Site\SiteConfigStore;

/**
 * Booking & scheduling API — generic appointment engine.
 *
 * Providers offer services inside availability blocks (recurring weekly
 * rules and one-off date rules, optionally restricted to a service).
 * Clients book appointments; practitioners manage their calendar.
 *
 * Public surface (no auth):
 *   GET /api/booking/providers
 *   GET /api/booking/services?provider_id=
 *   GET /api/booking/availability?provider_id=&service_id=&from=&to=
 *
 * Client surface (any authenticated user — bookings are always for self):
 *   GET  /api/booking/appointments/mine
 *   POST /api/booking/appointments
 *   GET  /api/booking/appointments/{id}
 *   POST /api/booking/appointments/{id}/cancel
 *   GET  /api/booking/intake/mine
 *   PUT  /api/booking/intake/mine
 *   POST /api/booking/intake/mine/submit
 *   GET  /api/booking/notes/mine
 *
 * Practitioner surface (provider owner or admin):
 *   GET    /api/booking/admin/providers
 *   POST   /api/booking/admin/providers
 *   PUT    /api/booking/admin/providers/{id}
 *   GET    /api/booking/admin/services?provider_id=
 *   POST   /api/booking/admin/services
 *   PUT    /api/booking/admin/services/{id}
 *   GET    /api/booking/admin/blocks?provider_id=
 *   POST   /api/booking/admin/blocks
 *   PUT    /api/booking/admin/blocks/{id}
 *   DELETE /api/booking/admin/blocks/{id}
 *   GET    /api/booking/admin/calendar?provider_id=&from=&to=
 *   GET    /api/booking/admin/schedule?provider_id=&view=&cursor=&day=
 *   GET    /api/booking/admin/week-grid?provider_id=
 *   PATCH  /api/booking/admin/appointments/{id}
 *   GET    /api/booking/admin/clients?provider_id=
 *   GET    /api/booking/admin/notes?provider_id=&client_user_id=&appointment_id=
 *   POST   /api/booking/admin/notes
 *   PUT    /api/booking/admin/notes/{id}
 *   DELETE /api/booking/admin/notes/{id}
 */
final class BookingApi
{
    private ?string $requestHost = null;

    public function __construct(
        private readonly ContentStore $store,
        private readonly ?SiteConfigStore $sites = null,
        private readonly ?string $urlSigningKey = null,
        private readonly ?Mailer $mailer = null,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}|null  $actor
     * @return array{status: int, body: mixed}
     */
    public function handle(string $method, string $path, array $query, array $input, ?array $actor, array $files = [], ?string $host = null): array
    {
        $this->requestHost = $host;

        // ---- Public -------------------------------------------------
        if ($method === 'GET' && $path === '/api/booking/providers') {
            $providers = array_map($this->publicProvider(...), $this->store->bookingProviders(activeOnly: true));
            // Policy acknowledgement requirement is site-level config —
            // surfaced per-provider so the booking UI can gate confirm.
            $ackRequired = $this->policyAckRequired();
            $policiesUrl = $this->policiesPageUrl() ?? '/policies';
            foreach ($providers as &$p) {
                $p['policy_ack_required'] = $ackRequired;
                $p['policies_url'] = $policiesUrl;
            }
            unset($p);

            return $this->ok($providers);
        }
        if ($method === 'GET' && $path === '/api/booking/services') {
            $providerId = isset($query['provider_id']) ? (int) $query['provider_id'] : null;

            return $this->ok(array_map($this->publicService(...), $this->store->bookingServices($providerId, activeOnly: true)));
        }
        if ($method === 'GET' && $path === '/api/booking/availability') {
            $providerId = (int) ($query['provider_id'] ?? 0);
            if ($providerId <= 0) {
                return $this->error('provider_id is required.');
            }
            $serviceId = isset($query['service_id']) && $query['service_id'] !== '' ? (int) $query['service_id'] : null;
            $from = (string) ($query['from'] ?? '');
            $to = (string) ($query['to'] ?? '');
            if ($from === '' || $to === '') {
                return $this->error('from and to dates (YYYY-MM-DD) are required.');
            }
            $result = $this->store->bookingAvailability($providerId, $serviceId, $from, $to);
            if ($result['provider'] === null) {
                return $this->error('Provider not found.', 404);
            }

            return $this->ok($result);
        }

        // Signed document download — time-limited HMAC link, no bearer
        // token required (the signature is the capability).
        if (preg_match('#^/api/booking/documents/(\d+)/download$#', $path, $m) === 1
            && $method === 'GET'
            && isset($query['expires'], $query['signature'])) {
            return $this->downloadDocumentSigned(
                (int) $m[1],
                (int) $query['expires'],
                (string) $query['signature']
            );
        }

        // ---- Guest booking + manage-token flows (unauthenticated) ----
        if ($method === 'POST' && $path === '/api/booking/appointments'
            && ($actor === null || (int) ($actor['user_id'] ?? 0) === 0)) {
            return $this->bookGuest($input);
        }
        if (preg_match('#^/api/booking/appointments/manage/([a-f0-9]{48})$#', $path, $m) === 1
            && $method === 'GET') {
            return $this->showManagedAppointment($m[1]);
        }
        if (preg_match('#^/api/booking/appointments/manage/([a-f0-9]{48})/cancel$#', $path, $m) === 1
            && $method === 'POST') {
            return $this->cancelManagedAppointment($m[1]);
        }
        if (preg_match('#^/api/booking/appointments/manage/([a-f0-9]{48})/reschedule$#', $path, $m) === 1
            && $method === 'POST') {
            return $this->rescheduleManagedAppointment($m[1], $input);
        }

        // ---- Client (authenticated) ---------------------------------
        if ($actor === null) {
            return $this->error('Authentication required.', 401);
        }
        $userId = (int) ($actor['user_id'] ?? 0);

        if ($method === 'GET' && $path === '/api/booking/appointments/mine') {
            return $this->ok(array_map(
                fn (array $a) => $this->clientAppointment($a),
                $this->store->bookingAppointments(['client_user_id' => $userId, 'limit' => 200])
            ));
        }
        if ($method === 'POST' && $path === '/api/booking/appointments') {
            return $this->book($input, $userId);
        }
        if (preg_match('#^/api/booking/appointments/(\d+)$#', $path, $m) === 1 && $method === 'GET') {
            return $this->showAppointment((int) $m[1], $actor);
        }
        if (preg_match('#^/api/booking/appointments/(\d+)$#', $path, $m) === 1 && $method === 'PATCH') {
            return $this->rescheduleAppointment((int) $m[1], $input, $actor);
        }
        if (preg_match('#^/api/booking/appointments/(\d+)/cancel$#', $path, $m) === 1 && $method === 'POST') {
            return $this->cancelAppointment((int) $m[1], $actor);
        }
        if ($method === 'GET' && $path === '/api/booking/intake/mine') {
            $this->audit(['user_id' => $userId, 'role' => 'client'], 'intake.client_view', 'intake', null, [
                'client_user_id' => $userId,
            ]);

            return $this->ok(['intake' => $this->publicIntake($this->store->bookingIntakeForClient($userId))]);
        }
        if ($method === 'PUT' && $path === '/api/booking/intake/mine') {
            return $this->saveIntake($input, $userId, submit: false);
        }
        if ($method === 'POST' && $path === '/api/booking/intake/mine/submit') {
            return $this->saveIntake($input, $userId, submit: true);
        }
        if ($method === 'GET' && $path === '/api/booking/documents/mine') {
            return $this->myDocuments($userId);
        }
        if (preg_match('#^/api/booking/documents/(\d+)/download$#', $path, $m) === 1 && $method === 'GET') {
            return $this->downloadDocument((int) $m[1], $actor);
        }
        if (preg_match('#^/api/booking/documents/(\d+)/link$#', $path, $m) === 1 && $method === 'POST') {
            return $this->documentLink((int) $m[1], $actor);
        }
        if ($method === 'GET' && $path === '/api/booking/notes/mine') {
            return $this->myNotes($userId);
        }

        // ---- Practitioner ---------------------------------------------
        if (! str_starts_with($path, '/api/booking/admin/')) {
            return $this->error('Not found.', 404);
        }

        return $this->practitioner($method, substr($path, strlen('/api/booking/admin')), $query, $input, $actor, $files);
    }

    // ------------------------------------------------------------------
    // Client flows
    // ------------------------------------------------------------------

    /** @param array<string, mixed> $input */
    private function book(array $input, int $clientUserId): array
    {
        return $this->createAppointment($input, $clientUserId, null);
    }

    /**
     * Guest booking — no account required. The appointment is created
     * with guest identity and managed afterwards via its manage_token
     * link (view / reschedule / cancel).
     *
     * @param  array<string, mixed>  $input
     */
    private function bookGuest(array $input): array
    {
        $name = trim((string) ($input['guest_name'] ?? $input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['guest_email'] ?? $input['email'] ?? '')));
        if ($name === '' || mb_strlen($name) > 120) {
            return $this->error('guest_name is required (max 120 characters).');
        }
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error('A valid guest_email is required.');
        }

        return $this->createAppointment($input, null, ['name' => $name, 'email' => $email]);
    }

    /**
     * Shared booking core for registered clients and guests.
     *
     * @param  array<string, mixed>  $input
     * @param  array{name: string, email: string}|null  $guest
     */
    private function createAppointment(array $input, ?int $clientUserId, ?array $guest): array
    {
        // Idempotent replay: a client-supplied key returns the original
        // appointment instead of double-booking on retry/refresh.
        $idemKey = trim((string) ($input['idempotency_key'] ?? ''));
        if ($idemKey !== '') {
            $existing = $this->store->findBookingAppointmentByIdempotency(
                $clientUserId,
                isset($guest['email']) ? (string) $guest['email'] : null,
                $idemKey
            );
            if ($existing !== null) {
                $out = $this->clientAppointment($existing);
                $out['manage_token'] = $existing['manage_token'];
                $out['idempotent_replay'] = true;

                return $this->ok(['appointment' => $out]);
            }
        }

        $providerId = (int) ($input['provider_id'] ?? 0);
        $provider = $this->store->findBookingProvider($providerId);
        if ($provider === null || (int) $provider['active'] !== 1) {
            return $this->error('Provider not found.', 404);
        }

        $serviceId = isset($input['service_id']) && $input['service_id'] !== '' ? (int) $input['service_id'] : null;
        $service = null;
        if ($serviceId !== null) {
            $service = $this->store->findBookingService($serviceId);
            if ($service === null || (int) $service['provider_id'] !== $providerId || (int) $service['active'] !== 1) {
                return $this->error('Service not found for this provider.', 404);
            }
        }

        $startsAt = (string) ($input['starts_at'] ?? '');
        $endsAt = (string) ($input['ends_at'] ?? '');
        if ($startsAt === '' || $endsAt === '') {
            // Default length from the service when the client only picked a start.
            if ($endsAt === '' && $service !== null && strtotime($startsAt) !== false) {
                $endsAt = gmdate('Y-m-d H:i:s', strtotime($startsAt) + (ContentStore::serviceSlotMinutes($service) * 60));
            } else {
                return $this->error('starts_at and ends_at are required.');
            }
        }

        if (! $this->store->bookingSlotWithinAvailability($providerId, $serviceId, $startsAt, $endsAt)) {
            return $this->error('That time is outside the provider\'s available hours.', 409);
        }

        // Policy acknowledgement — sites can require clients to accept
        // the current policies before booking (site.booking
        // .require_policy_ack). The accepted version + timestamp are
        // recorded on the appointment for the health-record trail.
        $ackRaw = $input['policy_acknowledged'] ?? false;
        $acknowledged = $ackRaw === true || $ackRaw === 1 || $ackRaw === 'true' || $ackRaw === '1';
        if ($this->policyAckRequired() && ! $acknowledged) {
            return $this->error('Please read and acknowledge the practice policies before booking.', 422);
        }
        $policyVersion = $acknowledged ? $this->currentPolicyVersion() : null;

        $intake = $clientUserId !== null
            ? $this->store->bookingIntakeForClient($clientUserId)
            : null;
        $intakeDone = $intake !== null && $intake['status'] === 'submitted';

        try {
            $appt = $this->store->createBookingAppointment([
                'provider_id' => $providerId,
                'client_user_id' => $clientUserId,
                'service_id' => $serviceId,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'price_cents' => $service['price_cents'] ?? null,
                'notes' => $input['notes'] ?? null,
                'guest_name' => $guest['name'] ?? null,
                'guest_email' => $guest['email'] ?? null,
                'intake_required' => $clientUserId !== null && ! $intakeDone,
                'policy_version' => $policyVersion,
                'policy_acknowledged_at' => $acknowledged ? gmdate('Y-m-d H:i:s') : null,
                'idempotency_key' => $idemKey !== '' ? $idemKey : null,
            ]);
        } catch (\RuntimeException $e) {
            return $this->error($e->getMessage(), 409);
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage());
        }

        $out = $this->clientAppointment($appt);
        $out['manage_token'] = $appt['manage_token'];
        $paymentUrl = $this->paymentUrlFor($appt);
        if ($paymentUrl !== null) {
            $out['payment_url'] = $paymentUrl;
        }

        $this->sendBookingConfirmation($appt, $guest, $clientUserId);

        return $this->ok(['appointment' => $out], 201);
    }

    /**
     * GET /api/booking/appointments/manage/{token} — guest manage view.
     * The token is the capability: whoever holds the link may view,
     * reschedule, and cancel the appointment.
     */
    private function showManagedAppointment(string $token): array
    {
        $appt = $this->store->findBookingAppointmentByToken($token);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }

        return $this->ok(['appointment' => $this->practitionerAppointment($appt)]);
    }

    /** POST /api/booking/appointments/manage/{token}/cancel */
    private function cancelManagedAppointment(string $token): array
    {
        $appt = $this->store->findBookingAppointmentByToken($token);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if (in_array($appt['status'], ['cancelled', 'completed', 'no_show'], true)) {
            return $this->error('Appointment cannot be cancelled.', 409);
        }
        $this->store->updateBookingAppointment((int) $appt['id'], ['status' => 'cancelled']);

        return $this->ok(['appointment' => $this->practitionerAppointment(
            $this->store->findBookingAppointment((int) $appt['id']))]);
    }

    /** POST /api/booking/appointments/manage/{token}/reschedule */
    private function rescheduleManagedAppointment(string $token, array $input): array
    {
        $appt = $this->store->findBookingAppointmentByToken($token);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if (! in_array($appt['status'], ['booked', 'confirmed'], true)) {
            return $this->error('This appointment cannot be rescheduled.', 409);
        }

        return $this->applyReschedule($appt, $input);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function showAppointment(int $id, array $actor): array
    {
        $appt = $this->store->findBookingAppointment($id);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if (! $this->canSeeAppointment($appt, $actor)) {
            return $this->error('Forbidden.', 403);
        }

        return $this->ok(['appointment' => $this->practitionerAppointment($appt)]);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function cancelAppointment(int $id, array $actor): array
    {
        $appt = $this->store->findBookingAppointment($id);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if (! $this->canSeeAppointment($appt, $actor)) {
            return $this->error('Forbidden.', 403);
        }
        if (in_array($appt['status'], ['cancelled', 'completed', 'no_show'], true)) {
            return $this->error('Appointment cannot be cancelled.', 409);
        }
        $this->store->updateBookingAppointment($id, ['status' => 'cancelled']);

        return $this->ok(['appointment' => $this->practitionerAppointment($this->store->findBookingAppointment($id))]);
    }

    /** @param array<string, mixed> $input */
    private function saveIntake(array $input, int $clientUserId, bool $submit): array
    {
        $payload = $input['payload'] ?? $input;
        if (! is_array($payload)) {
            return $this->error('payload must be an object.');
        }
        // Empty payload (e.g. a bare submit) preserves the stored draft.
        $payload = $payload === [] ? null : $payload;
        $row = $this->store->upsertBookingIntake($clientUserId, [
            'payload' => $payload,
            'status' => $submit ? 'submitted' : 'draft',
            'policy_version' => $submit ? $this->currentPolicyVersion() : null,
        ]);
        if ($submit) {
            // Mark pending appointments as intake-complete — booked and
            // already-confirmed visits alike.
            foreach ($this->store->bookingAppointments(['client_user_id' => $clientUserId, 'limit' => 200]) as $appt) {
                if ($appt['intake_status'] === 'required'
                    && in_array($appt['status'], ['booked', 'confirmed'], true)) {
                    $this->store->updateBookingAppointment((int) $appt['id'], ['intake_status' => 'submitted']);
                }
            }
        }

        $this->audit(['user_id' => $clientUserId, 'role' => 'client'],
            $submit ? 'intake.submit' : 'intake.save', 'intake',
            $row !== null ? (int) $row['id'] : null,
            ['client_user_id' => $clientUserId]);

        if ($submit) {
            $this->sendIntakeReceipt($clientUserId);
        }

        return $this->ok(['intake' => $this->publicIntake($row)]);
    }

    // ------------------------------------------------------------------
    // Practitioner surface
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function practitioner(string $method, string $path, array $query, array $input, array $actor, array $files = []): array
    {
        // providers
        if ($method === 'GET' && $path === '/providers') {
            return $this->ok(array_map($this->publicProvider(...), $this->store->bookingProviders()));
        }
        if ($method === 'POST' && $path === '/providers') {
            $name = trim((string) ($input['name'] ?? ''));
            if ($name === '') {
                return $this->error('name is required.');
            }

            return $this->ok(['provider' => $this->publicProvider(
                $this->store->createBookingProvider([
                    'user_id' => $this->isAdmin($actor)
                        ? ($input['user_id'] ?? $actor['user_id'] ?? null)
                        : $actor['user_id'],
                    'name' => $name,
                    'timezone' => $input['timezone'] ?? 'America/Vancouver',
                    'active' => $input['active'] ?? 1,
                ])
            )], 201);
        }
        if (preg_match('#^/providers/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            $id = (int) $m[1];
            if (! $this->isProviderOwner($id, $actor) && ! $this->isAdmin($actor)) {
                return $this->error('Forbidden.', 403);
            }
            $this->store->updateBookingProvider($id, $input);

            return $this->ok(['provider' => $this->publicProvider($this->store->findBookingProvider($id))]);
        }

        // services
        if ($method === 'GET' && $path === '/services') {
            $providerId = isset($query['provider_id']) ? (int) $query['provider_id'] : null;

            return $this->ok(array_map($this->publicService(...), $this->store->bookingServices($providerId)));
        }
        if ($method === 'POST' && $path === '/services') {
            return $this->saveService($input, null, $actor);
        }
        if (preg_match('#^/services/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->saveService($input, (int) $m[1], $actor);
        }

        // availability blocks
        if ($method === 'GET' && $path === '/blocks') {
            $providerId = (int) ($query['provider_id'] ?? 0);
            if ($providerId <= 0) {
                return $this->error('provider_id is required.');
            }
            if (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor)) {
                return $this->error('Forbidden.', 403);
            }

            return $this->ok(array_map(
                $this->publicBlock(...),
                $this->store->bookingBlocks($providerId)
            ));
        }
        if ($method === 'POST' && $path === '/blocks') {
            return $this->saveBlock($input, null, $actor);
        }
        if (preg_match('#^/blocks/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->saveBlock($input, (int) $m[1], $actor);
        }
        if (preg_match('#^/blocks/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            $block = $this->store->findBookingBlock((int) $m[1]);
            if ($block === null) {
                return $this->error('Block not found.', 404);
            }
            if (! $this->isProviderOwner((int) $block['provider_id'], $actor) && ! $this->isAdmin($actor)) {
                return $this->error('Forbidden.', 403);
            }

            return $this->store->deleteBookingBlock((int) $m[1])
                ? $this->ok(['ok' => true])
                : $this->error('Block not found.', 404);
        }

        // calendar
        if ($method === 'GET' && $path === '/calendar') {
            return $this->calendar($query, $actor);
        }
        if ($method === 'GET' && $path === '/schedule') {
            return $this->schedule($query, $actor);
        }
        if ($method === 'GET' && $path === '/week-grid') {
            return $this->availabilityGrid($query, $actor);
        }

        // appointment management
        if (preg_match('#^/appointments/(\d+)$#', $path, $m) === 1 && $method === 'PATCH') {
            return $this->updateAppointment((int) $m[1], $input, $actor);
        }

        // clients
        if ($method === 'GET' && $path === '/clients') {
            return $this->clients($query, $actor);
        }
        if ($method === 'GET' && $path === '/intake') {
            return $this->adminIntake($query, $actor);
        }

        // documents
        if ($method === 'GET' && $path === '/documents') {
            return $this->adminDocuments($query, $actor);
        }
        if ($method === 'POST' && $path === '/documents') {
            return $this->uploadDocument($input, $files, $actor);
        }
        if (preg_match('#^/documents/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->updateDocument((int) $m[1], $input, $actor);
        }
        if (preg_match('#^/documents/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->deleteDocument((int) $m[1], $actor);
        }
        if (preg_match('#^/documents/(\d+)/link$#', $path, $m) === 1 && $method === 'POST') {
            return $this->adminDocumentLink((int) $m[1], $actor);
        }

        // treatment notes
        if ($method === 'GET' && $path === '/notes') {
            return $this->adminNotes($query, $actor);
        }
        if ($method === 'POST' && $path === '/notes') {
            return $this->saveNote($input, null, $actor);
        }
        if (preg_match('#^/notes/(\d+)$#', $path, $m) === 1 && $method === 'PUT') {
            return $this->saveNote($input, (int) $m[1], $actor);
        }
        if (preg_match('#^/notes/(\d+)$#', $path, $m) === 1 && $method === 'DELETE') {
            return $this->deleteNote((int) $m[1], $actor);
        }

        return $this->error('Not found.', 404);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function saveService(array $input, ?int $id, array $actor): array
    {
        $providerId = (int) ($input['provider_id'] ?? 0);
        if ($providerId <= 0 || $this->store->findBookingProvider($providerId) === null) {
            return $this->error('provider_id is required and must reference a provider.');
        }
        if ($id !== null) {
            $service = $this->store->findBookingService($id);
            if ($service === null) {
                return $this->error('Service not found.', 404);
            }
            $providerId = (int) $service['provider_id'];
        }
        if (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }
        if (trim((string) ($input['name'] ?? '')) === '') {
            return $this->error('name is required.');
        }
        if ($id === null) {
            return $this->ok(['service' => $this->publicService($this->store->createBookingService($input))], 201);
        }
        unset($input['id']);
        $this->store->updateBookingService($id, $input);

        return $this->ok(['service' => $this->publicService($this->store->findBookingService($id))]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function saveBlock(array $input, ?int $id, array $actor): array
    {
        $existing = null;
        if ($id !== null) {
            $existing = $this->store->findBookingBlock($id);
            if ($existing === null) {
                return $this->error('Block not found.', 404);
            }
        }
        $providerId = (int) ($input['provider_id'] ?? $existing['provider_id'] ?? 0);
        if ($providerId <= 0 && $id === null) {
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || $this->store->findBookingProvider($providerId) === null) {
            return $this->error('provider_id is required and must reference a provider.');
        }
        if (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }
        $kind = (string) ($input['kind'] ?? $existing['kind'] ?? 'open');
        if (! in_array($kind, ['open', 'off'], true)) {
            return $this->error("kind must be 'open' or 'off'.");
        }
        $weekday = $input['weekday'] ?? $existing['weekday'] ?? null;
        $date = $input['date'] ?? $existing['date'] ?? null;
        $hasWeekday = $weekday !== null && $weekday !== '';
        $hasDate = $date !== null && trim((string) $date) !== '';
        if ($hasWeekday === $hasDate) {
            return $this->error('Exactly one of weekday (recurring) or date (one-off) is required.');
        }
        $startMin = $input['start_min'] ?? $existing['start_min'] ?? null;
        $endMin = $input['end_min'] ?? $existing['end_min'] ?? null;
        // Template forms send "HH:MM" strings; convert to minutes.
        foreach (['start' => 'start_min', 'end' => 'end_min'] as $strKey => $minKey) {
            if (($input[$minKey] ?? null) === null && isset($input[$strKey]) && is_string($input[$strKey])) {
                if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($input[$strKey]), $tm) === 1) {
                    $mins = ((int) $tm[1]) * 60 + (int) $tm[2];
                    if ($strKey === 'start') {
                        $startMin = $mins;
                    } else {
                        $endMin = $mins;
                    }
                }
            }
        }
        if ($startMin === null || $endMin === null
            || (int) $startMin < 0 || (int) $endMin > 1440
            || (int) $endMin <= (int) $startMin) {
            return $this->error('start_min/end_min must satisfy 0 <= start < end <= 1440.');
        }
        // service_ids (multi-skill JSON list) supersedes the legacy single
        // service_id. An empty list means "all services" → stored as NULL.
        $serviceIds = null;
        $serviceId = $input['service_id'] ?? $existing['service_id'] ?? null;
        if (array_key_exists('service_ids', $input)) {
            $raw = $input['service_ids'];
            if (is_string($raw)) {
                $raw = array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== '');
            }
            $ids = is_array($raw) ? $raw : [];
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $serviceIds = $ids === [] ? null : json_encode($ids);
            $serviceId = null;
        } elseif ($id !== null && ($existing['service_ids'] ?? null) !== null
            && ! array_key_exists('service_id', $input)) {
            // Partial update that doesn't touch skills — keep existing JSON.
            $serviceIds = $existing['service_ids'];
        } else {
            $serviceIds = null;
        }
        $blockInput = [
            'kind' => $kind,
            'service_id' => $serviceId,
            'service_ids' => $serviceIds,
            'weekday' => $hasWeekday ? (int) $weekday : null,
            'date' => $hasDate ? (string) $date : null,
            'start_min' => (int) $startMin,
            'end_min' => (int) $endMin,
            'active' => $input['active'] ?? $existing['active'] ?? 1,
        ];
        if ($id === null) {
            $blockInput['provider_id'] = $providerId;
            $created = $this->store->createBookingBlock($blockInput);

            return $this->ok(['block' => $this->publicBlock($created)], 201);
        }
        $this->store->updateBookingBlock($id, $blockInput);

        return $this->ok(['block' => $this->publicBlock($this->store->findBookingBlock($id))]);
    }

    /** Decode service_ids JSON for API consumers. @param array<string, mixed> $b */
    private const WEEKDAY_NAMES = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    /** Decode service_ids JSON for API consumers. @param array<string, mixed> $b */
    private function publicBlock(array $b): array
    {
        $b['service_ids'] = isset($b['service_ids']) && $b['service_ids'] !== null && $b['service_ids'] !== ''
            ? json_decode((string) $b['service_ids'], true)
            : null;
        $b['kind_label'] = ($b['kind'] ?? 'open') === 'off' ? 'Blocked' : 'Open';
        $start = (int) ($b['start_min'] ?? 0);
        $end = (int) ($b['end_min'] ?? 0);
        $b['time_label'] = $this->hhmm($start).'-'.$this->hhmm($end);
        if (($b['weekday'] ?? null) !== null && $b['weekday'] !== '') {
            $wd = (int) $b['weekday'];
            $b['when_label'] = (self::WEEKDAY_NAMES[$wd % 7] ?? '?').' weekly';
        } else {
            $b['when_label'] = (string) ($b['date'] ?? '');
        }
        $ids = $b['service_ids'];
        $names = [];
        foreach (is_array($ids) ? $ids : [] as $sid) {
            $svc = $this->store->findBookingService((int) $sid);
            if ($svc !== null) {
                $names[] = (string) ($svc['name'] ?? $sid);
            }
        }
        $b['skills_label'] = $names === [] ? 'All services' : implode(', ', $names);
        $b['service_ids_csv'] = is_array($ids) ? implode(',', $ids) : '';
        $b['active'] = (int) ($b['active'] ?? 1) === 1;

        return $b;
    }

    private function hhmm(int $mins): string
    {
        return sprintf('%02d:%02d', intdiv($mins, 60), $mins % 60);
    }

    /** @param array<string, mixed> $query */
    private function calendar(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            // Default to the actor's own provider.
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }
        $filters = ['provider_id' => $providerId, 'limit' => 500];
        if (! empty($query['from'])) {
            $filters['from'] = (string) $query['from'];
        }
        if (! empty($query['to'])) {
            $filters['to'] = (string) $query['to'];
        }
        $appts = array_map(fn (array $a) => $this->practitionerAppointment($a), $this->store->bookingAppointments($filters));

        return $this->ok(['appointments' => $appts]);
    }

    /**
     * Rendered calendar period for server-driven templates: month cells,
     * week columns with positioned bars, or a single day — plus the
     * selected day's appointment list. Dates/times are computed in the
     * provider's timezone (appointments are stored UTC).
     *
     * @param  array<string, mixed>  $query
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function schedule(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        $provider = $providerId > 0 ? $this->store->findBookingProvider($providerId) : null;
        if ($provider === null || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }

        $viewParam = (string) ($query['view'] ?? 'month');
        $view = in_array($viewParam, ['month', 'week', 'day'], true) ? $viewParam : 'month';

        try {
            $tz = new \DateTimeZone((string) ($provider['timezone'] ?? 'UTC'));
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $utcTz = new \DateTimeZone('UTC');

        $today = new \DateTimeImmutable('now', $tz);
        $todayStr = $today->format('Y-m-d');

        // cursor: 'YYYY-MM' or 'YYYY-MM-DD' — normalized to a day.
        $cursorRaw = trim((string) ($query['cursor'] ?? ''));
        $cursorDay = null;
        if (preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $cursorRaw) === 1) {
            $candidate = strlen($cursorRaw) === 7 ? $cursorRaw.'-01' : $cursorRaw;
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $candidate, $tz);
            if ($dt !== false && $dt->format('Y-m-d') === $candidate) {
                $cursorDay = $candidate;
            }
        }
        $cursorDay ??= $todayStr;
        $cursor = new \DateTimeImmutable($cursorDay.' 12:00:00', $tz);

        $dayParam = trim((string) ($query['day'] ?? ''));
        $selectedDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $dayParam) === 1 ? $dayParam : null;

        // Period bounds (provider-local dates).
        if ($view === 'month') {
            $monthStart = $cursor->modify('first day of this month');
            $periodStart = $monthStart->modify('-'.((int) $monthStart->format('w')).' days');
            $periodEnd = $monthStart->modify('last day of this month');
        } elseif ($view === 'week') {
            $periodStart = $cursor->modify('-'.((int) $cursor->format('w')).' days');
            $periodEnd = $periodStart->modify('+6 days');
        } else {
            $periodStart = $cursor->modify('midnight');
            $periodEnd = $periodStart;
        }

        // Fetch a padded window (provider-local → UTC) so tz edges are covered.
        $fromUtc = $periodStart->modify('-1 day')->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $toUtc = $periodEnd->modify('+2 days')->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $rows = $this->store->bookingAppointments([
            'provider_id' => $providerId,
            'from' => $fromUtc,
            'to' => $toUtc,
            'limit' => 500,
        ]);

        // Group appointments by provider-local day.
        $byDay = [];
        foreach ($rows as $a) {
            $local = $this->scheduleLocal($a, $tz, $utcTz);
            if ($local === null) {
                continue;
            }
            $byDay[$local['day']][] = $local['appt'] + ['_start' => $local['start'], '_end' => $local['end']];
        }
        foreach ($byDay as &$list) {
            usort($list, fn (array $x, array $y) => strcmp((string) $x['_start']->format('Y-m-d H:i:s'), (string) $y['_start']->format('Y-m-d H:i:s')));
        }
        unset($list);

        $out = [
            'view' => $view,
            'period_label' => $this->schedulePeriodLabel($view, $periodStart, $periodEnd),
            'prev_cursor' => $this->scheduleCursor($view, $periodStart, '-1'),
            'next_cursor' => $this->scheduleCursor($view, $periodStart, '+1'),
            'today_cursor' => $view === 'month' ? $today->format('Y-m') : $todayStr,
            'today_day' => $todayStr,
        ];

        if ($view === 'month') {
            $out['cells'] = $this->scheduleMonthCells($monthStart, $byDay, $todayStr, $selectedDay);
        } elseif ($view === 'week') {
            $week = $this->scheduleWeekDays($periodStart, $byDay, $todayStr, $selectedDay);
            $out['days'] = $week['days'];
            $out['week_height_px'] = $week['height_px'];
        } else {
            $dayKey = $periodStart->format('Y-m-d');
            $out['day_detail'] = $this->scheduleDayDetail($periodStart, $byDay[$dayKey] ?? [], $tz);
        }

        if ($view !== 'day' && $selectedDay !== null) {
            $selDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $selectedDay, $tz);
            if ($selDate !== false) {
                $out['selected'] = $this->scheduleDayDetail($selDate, $byDay[$selectedDay] ?? [], $tz);
            }
        }

        return $this->ok(['schedule' => $out]);
    }

    /**
     * Appointment row + local start/end for schedule rendering.
     *
     * @return array{day: string, start: \DateTimeImmutable, end: \DateTimeImmutable, appt: array<string, mixed>}|null
     */
    private function scheduleLocal(array $a, \DateTimeZone $tz, \DateTimeZone $utcTz): ?array
    {
        $start = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', (string) ($a['starts_at'] ?? ''), $utcTz);
        if ($start === false) {
            $start = strtotime((string) ($a['starts_at'] ?? ''));
            $start = $start === false ? null : (new \DateTimeImmutable('@'.$start))->setTimezone($utcTz);
        }
        if (! $start instanceof \DateTimeImmutable) {
            return null;
        }
        $start = $start->setTimezone($tz);
        $endRaw = (string) ($a['ends_at'] ?? '');
        $end = $endRaw !== '' ? \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $endRaw, $utcTz) : false;
        $end = $end instanceof \DateTimeImmutable ? $end->setTimezone($tz) : $start->modify('+30 minutes');

        return [
            'day' => $start->format('Y-m-d'),
            'start' => $start,
            'end' => $end,
            'appt' => $this->scheduleApptRow($a, $start, $end),
        ];
    }

    /** Display row for a day-detail list (status actions included). */
    private function scheduleApptRow(array $a, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $pub = $this->practitionerAppointment($a);

        return $pub + [
            'time_label' => $start->format('g:ia'),
            'end_label' => $end->format('g:ia'),
            'start_min' => ((int) $start->format('G')) * 60 + (int) $start->format('i'),
            'end_min' => ((int) $end->format('G')) * 60 + (int) $end->format('i'),
            'day' => $start->format('Y-m-d'),
        ];
    }

    /** @param array<string, list<array<string, mixed>>> $byDay */
    private function scheduleMonthCells(\DateTimeImmutable $monthStart, array $byDay, string $todayStr, ?string $selectedDay): array
    {
        $cells = [];
        $lead = (int) $monthStart->format('w'); // 0=Sunday
        for ($i = 0; $i < $lead; $i++) {
            $cells[] = ['blank' => true];
        }
        $daysInMonth = (int) $monthStart->format('t');
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $date = $monthStart->format('Y-m-').str_pad((string) $d, 2, '0', STR_PAD_LEFT);
            $isToday = $date === $todayStr;
            $isSel = $date === $selectedDay;
            $bg = $isSel ? 'rgba(90,140,90,0.35)' : ($isToday ? 'rgba(90,140,90,0.15)' : 'transparent');
            $cells[] = [
                'blank' => false,
                'date' => $date,
                'day_num' => $d,
                'is_today' => $isToday,
                'is_selected' => $isSel,
                'count' => count($byDay[$date] ?? []),
                'cell_style' => 'min-height:44px;border-radius:6px;border:1px solid rgba(128,128,128,0.25);'
                    .'background:'.$bg.';cursor:pointer;display:flex;flex-direction:column;'
                    .'align-items:center;justify-content:flex-start;padding:2px;font-size:0.8rem;color:inherit;',
                'num_style' => $isToday ? 'font-weight:700;' : '',
            ];
        }

        return $cells;
    }

    /**
     * Week columns with pre-positioned appointment bars.
     *
     * @param  array<string, list<array<string, mixed>>>  $byDay
     * @return array{days: list<array<string, mixed>>, height_px: int}
     */
    private function scheduleWeekDays(\DateTimeImmutable $weekStart, array $byDay, string $todayStr, ?string $selectedDay): array
    {
        $pxPerHour = 44.0;
        $weekdays = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

        // Visible hour range: data ± 1h, clamped to the day; default 8–19.
        $minMin = 1440;
        $maxMin = 0;
        for ($di = 0; $di < 7; $di++) {
            $day = $weekStart->modify('+'.$di.' days')->format('Y-m-d');
            foreach ($byDay[$day] ?? [] as $a) {
                $minMin = min($minMin, (int) $a['start_min']);
                $maxMin = max($maxMin, (int) $a['end_min']);
            }
        }
        $startHour = $minMin === 1440 ? 8 : max(0, intdiv($minMin, 60) - 1);
        $endHour = $maxMin === 0 ? 19 : min(24, intdiv($maxMin + 59, 60) + 1);
        if ($endHour <= $startHour) {
            $endHour = $startHour + 1;
        }
        $rangeStart = $startHour * 60;
        $rangeEnd = $endHour * 60;
        $spanMin = $rangeEnd - $rangeStart;
        $heightPx = (int) round($spanMin / 60 * $pxPerHour);
        $yFor = fn (int $min) => ($min - $rangeStart) / 60 * $pxPerHour;

        $days = [];
        for ($di = 0; $di < 7; $di++) {
            $date = $weekStart->modify('+'.$di.' days');
            $dayKey = $date->format('Y-m-d');
            $isToday = $dayKey === $todayStr;
            $isSel = $dayKey === $selectedDay;
            $bars = [];
            foreach ($byDay[$dayKey] ?? [] as $a) {
                $status = (string) ($a['status'] ?? 'booked');
                $cancelled = $status === 'cancelled' || $status === 'no_show';
                $sMin = max($rangeStart, min((int) $a['start_min'], $rangeStart + $spanMin));
                $eMin = min($rangeEnd, max((int) $a['end_min'], $sMin + 15));
                $top = $yFor($sMin) + 1;
                $h = max(16.0, min(200.0, $yFor($eMin) - $yFor($sMin) - 2));
                $bars[] = [
                    'bar_style' => 'position:absolute;left:2px;right:2px;top:'.round($top, 1).'px;height:'.round($h, 1).'px;'
                        .'border:none;border-left:3px solid '.($cancelled ? 'rgba(180,80,80,0.7)' : 'rgba(90,140,90,0.8)').';'
                        .'border-radius:4px;font-size:0.6rem;text-align:left;padding:1px 4px;overflow:hidden;cursor:pointer;'
                        .'color:inherit;background:'.($cancelled ? 'rgba(180,80,80,0.12)' : ($status === 'completed' ? 'rgba(90,140,90,0.15)' : 'rgba(90,140,90,0.28)')).';'
                        .($cancelled ? 'opacity:0.55;' : ''),
                    'bar_label' => $a['time_label'].' '.($a['client_name'] ?? 'Client'),
                    'bar_title' => ($a['client_name'] ?? 'Client').' · '.($a['service_name'] ?? 'Session').' · '.$status,
                ];
            }
            $days[] = [
                'date' => $dayKey,
                'weekday_label' => $weekdays[(int) $date->format('w')],
                'day_num' => (int) $date->format('j'),
                'is_today' => $isToday,
                'is_selected' => $isSel,
                'header_style' => 'border:none;border-radius:8px 8px 0 0;padding:4px 2px;cursor:pointer;'
                    .'font-size:0.75rem;color:inherit;display:flex;flex-direction:column;align-items:center;'
                    .'background:'.($isSel ? 'rgba(90,140,90,0.3)' : ($isToday ? 'rgba(90,140,90,0.15)' : 'transparent')).';',
                'num_style' => $isToday ? 'font-weight:700;' : '',
                'cell_height_px' => $heightPx,
                'bars' => $bars,
            ];
        }

        return ['days' => $days, 'height_px' => $heightPx];
    }

    /**
     * Day-detail block: title + appointment rows for status actions.
     *
     * @param  list<array<string, mixed>>  $dayAppts
     * @return array{title: string, appointments: list<array<string, mixed>>}
     */
    private function scheduleDayDetail(\DateTimeImmutable $day, array $dayAppts, \DateTimeZone $tz): array
    {
        $rows = array_map(fn (array $a) => [
            'id' => $a['id'],
            'time_label' => $a['time_label'],
            'end_label' => $a['end_label'],
            'client_name' => $a['client_name'] ?? 'Client',
            'service_name' => $a['service_name'] ?? 'Session',
            'status' => $a['status'] ?? 'booked',
            'intake_label' => $a['intake_label'] ?? '',
        ], $dayAppts);

        return [
            'title' => $day->format('D F j'),
            'appointments' => $rows,
        ];
    }

    private function schedulePeriodLabel(string $view, \DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        return match ($view) {
            'week' => $start->format('M j').' – '.($start->format('Y') === $end->format('Y')
                ? ($start->format('m') === $end->format('m') ? $end->format('j') : $end->format('M j')).', '.$end->format('Y')
                : $end->format('M j, Y')),
            'day' => $start->format('D F j'),
            default => $start->format('F Y'),
        };
    }

    /** Prev/next cursor in the view's own format. */
    private function scheduleCursor(string $view, \DateTimeImmutable $periodStart, string $direction): string
    {
        $step = $view === 'month' ? ($direction === '-1' ? '-1 month' : '+1 month')
            : ($view === 'week' ? ($direction === '-1' ? '-7 days' : '+7 days')
            : ($direction === '-1' ? '-1 day' : '+1 day'));
        $target = $periodStart->modify($step);

        return $view === 'month' ? $target->format('Y-m') : $target->format('Y-m-d');
    }

    /** @param array<string, mixed> $input */
    private function updateAppointment(int $id, array $input, array $actor): array
    {
        $appt = $this->store->findBookingAppointment($id);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if (! $this->isProviderOwner((int) $appt['provider_id'], $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }

        $allowed = ['status', 'starts_at', 'ends_at', 'service_id', 'price_cents', 'notes', 'intake_status'];
        $patch = array_intersect_key($input, array_flip($allowed));

        // First-visit intake enforcement: an appointment that required
        // intake can't be confirmed or completed until the client submits
        // the form or the practitioner waives it (print-and-bring fallback).
        if (isset($patch['status'])
            && in_array($patch['status'], ['confirmed', 'completed'], true)
            && $appt['intake_status'] === 'required'
            && ! in_array($patch['intake_status'] ?? '', ['submitted', 'waived'], true)) {
            return $this->error(
                'Intake required before confirming — the client must submit their intake form, or mark it waived for print-and-bring.',
                409
            );
        }
        if (isset($patch['intake_status'])
            && ! in_array($patch['intake_status'], ['none', 'required', 'submitted', 'waived'], true)) {
            return $this->error('intake_status must be one of: none, required, submitted, waived.');
        }

        // Re-check conflicts when the time moves.
        if (isset($patch['starts_at']) || isset($patch['ends_at'])) {
            $newStart = (string) ($patch['starts_at'] ?? $appt['starts_at']);
            $newEnd = (string) ($patch['ends_at'] ?? $appt['ends_at']);
            if ($this->conflictsWithOthers((int) $appt['provider_id'], $newStart, $newEnd, $id)) {
                return $this->error('New time conflicts with an existing appointment.', 409);
            }
        }

        if (! $this->store->updateBookingAppointment($id, $patch)) {
            return $this->error('Appointment not found.', 404);
        }

        return $this->ok(['appointment' => $this->practitionerAppointment($this->store->findBookingAppointment($id))]);
    }

    /**
     * Client reschedule: the appointment owner may move their own booked or
     * confirmed appointment to a new time (conflict-checked).
     *
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function rescheduleAppointment(int $id, array $input, array $actor): array
    {
        $appt = $this->store->findBookingAppointment($id);
        if ($appt === null) {
            return $this->error('Appointment not found.', 404);
        }
        if ((int) $appt['client_user_id'] !== (int) ($actor['user_id'] ?? 0)) {
            return $this->error('Forbidden.', 403);
        }
        if (! in_array($appt['status'], ['booked', 'confirmed'], true)) {
            return $this->error('This appointment cannot be rescheduled.', 409);
        }

        return $this->applyReschedule($appt, $input);
    }

    /**
     * Shared reschedule core — patch building, conflict + availability
     * checks, persistence. Used by the client endpoint and the
     * manage-token guest flow.
     *
     * @param  array<string, mixed>  $appt
     * @param  array<string, mixed>  $input
     */
    private function applyReschedule(array $appt, array $input): array
    {
        $patch = [];
        if (isset($input['starts_at'])) {
            $patch['starts_at'] = (string) $input['starts_at'];
        }
        if (isset($input['ends_at'])) {
            $patch['ends_at'] = (string) $input['ends_at'];
        }
        if (isset($input['notes'])) {
            $patch['notes'] = $input['notes'];
        }
        if ($patch === []) {
            return $this->error('Nothing to update.');
        }

        // Default the end time from the service duration when only a new
        // start was supplied.
        if (isset($patch['starts_at']) && ! isset($patch['ends_at'])) {
            $service = $appt['service_id'] !== null
                ? $this->store->findBookingService((int) $appt['service_id'])
                : null;
            $duration = $service !== null
                ? ContentStore::serviceSlotMinutes($service)
                : 60;
            $patch['ends_at'] = gmdate('Y-m-d H:i:s', strtotime($patch['starts_at']) + $duration * 60);
        }

        $newStart = (string) ($patch['starts_at'] ?? $appt['starts_at']);
        $newEnd = (string) ($patch['ends_at'] ?? $appt['ends_at']);
        if ($this->conflictsWithOthers((int) $appt['provider_id'], $newStart, $newEnd, (int) $appt['id'])) {
            return $this->error('That time is no longer available.', 409);
        }
        if ((isset($patch['starts_at']) || isset($patch['ends_at']))
            && ! $this->store->bookingSlotWithinAvailability(
                (int) $appt['provider_id'],
                $appt['service_id'] !== null ? (int) $appt['service_id'] : null,
                $newStart, $newEnd, (int) $appt['id'])) {
            return $this->error('That time is outside the provider\'s available hours.', 409);
        }

        if (! $this->store->updateBookingAppointment((int) $appt['id'], $patch)) {
            return $this->error('Appointment not found.', 404);
        }

        return $this->ok(['appointment' => $this->clientAppointment($this->store->findBookingAppointment((int) $appt['id']))]);
    }

    /** Whether [start, end) overlaps another live appointment for the provider. */
    private function conflictsWithOthers(int $providerId, string $start, string $end, int $excludeId): bool
    {
        // Normalize to the stored 'Y-m-d H:i:s' UTC form — callers may pass
        // ISO-8601 with T/Z, which would corrupt the string comparisons below.
        $start = gmdate('Y-m-d H:i:s', strtotime($start));
        $end = gmdate('Y-m-d H:i:s', strtotime($end));

        // The store filters on starts_at only, so widen the window well beyond
        // the slot — an appointment that started earlier can still overlap.
        $probe = $this->store->bookingAppointments([
            'provider_id' => $providerId,
            'from' => gmdate('Y-m-d H:i:s', strtotime($start) - 86400),
            'to' => gmdate('Y-m-d H:i:s', strtotime($end) + 86400),
            'limit' => 100,
        ]);
        foreach ($probe as $other) {
            if ((int) $other['id'] === $excludeId || in_array($other['status'], ['cancelled', 'no_show'], true)) {
                continue;
            }
            if ((string) $other['starts_at'] < $end && (string) $other['ends_at'] > $start) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Documents — practitioner uploads; clients see shared ones only
    // ------------------------------------------------------------------

    private const DOCUMENT_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'text/plain' => 'txt',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    ];

    private const DOCUMENT_MAX_BYTES = 15 * 1024 * 1024;

    /** Provider ids the client has (or had) appointments with. */
    private function clientProviderIds(int $userId): array
    {
        $ids = [];
        foreach ($this->store->bookingAppointments(['client_user_id' => $userId, 'limit' => 500]) as $a) {
            $ids[(int) $a['provider_id']] = true;
        }

        return array_keys($ids);
    }

    /** Whether the client may see/download this document. */
    private function clientCanAccessDocument(array $doc, int $userId): bool
    {
        if ((int) ($doc['shared_with_client'] ?? 0) !== 1) {
            return false;
        }
        if ($doc['client_user_id'] !== null && (int) $doc['client_user_id'] !== $userId) {
            return false;
        }

        return in_array((int) $doc['provider_id'], $this->clientProviderIds($userId), true);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function canManageDocument(array $doc, array $actor): bool
    {
        return $this->isProviderOwner((int) $doc['provider_id'], $actor) || $this->isAdmin($actor);
    }

    /** @return array{status: int, body: mixed} */
    private function myDocuments(int $userId): array
    {
        $providerIds = $this->clientProviderIds($userId);
        if ($providerIds === []) {
            return $this->ok(['documents' => []]);
        }
        $docs = [];
        foreach ($providerIds as $pid) {
            foreach ($this->store->bookingDocuments([
                'provider_id' => $pid,
                'shared_with_client' => true,
                'limit' => 200,
            ]) as $doc) {
                if ($doc['client_user_id'] === null || (int) $doc['client_user_id'] === $userId) {
                    $docs[] = $this->publicDocument($doc);
                }
            }
        }
        usort($docs, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        $this->audit(['user_id' => $userId, 'role' => 'client'], 'document.client_list', 'document', null, [
            'count' => count($docs),
        ]);

        return $this->ok(['documents' => $docs]);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function downloadDocument(int $id, array $actor): array
    {
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }
        $userId = (int) ($actor['user_id'] ?? 0);
        $allowed = $this->canManageDocument($doc, $actor)
            || ($userId > 0 && $this->clientCanAccessDocument($doc, $userId));
        if (! $allowed) {
            return $this->error('Forbidden.', 403);
        }

        return $this->serveDocument($doc, $actor, 'bearer');
    }

    /**
     * POST /api/booking/documents/{id}/link — mint a short-lived signed
     * download URL for a client who can already download the document.
     *
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function documentLink(int $id, array $actor): array
    {
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }
        $userId = (int) ($actor['user_id'] ?? 0);
        $allowed = $this->canManageDocument($doc, $actor)
            || ($userId > 0 && $this->clientCanAccessDocument($doc, $userId));
        if (! $allowed) {
            return $this->error('Forbidden.', 403);
        }

        return $this->mintDocumentLink($doc, $actor);
    }

    /**
     * POST /api/booking/admin/documents/{id}/link — practitioner-side
     * signed link for sharing (e.g. emailing a download to a client).
     *
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function adminDocumentLink(int $id, array $actor): array
    {
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }
        if (! $this->canManageDocument($doc, $actor)) {
            return $this->error('Forbidden.', 403);
        }

        return $this->mintDocumentLink($doc, $actor);
    }

    /** @param array<string, mixed> $doc */
    private function mintDocumentLink(array $doc, array $actor): array
    {
        if ($this->urlSigningKey === null || $this->urlSigningKey === '') {
            return $this->error('Signed links are not configured.', 503);
        }
        // 15-minute links — long enough to click through, short enough
        // that a forwarded URL stops working quickly.
        $expires = time() + 900;
        $id = (int) $doc['id'];
        $signature = hash_hmac('sha256', "{$id}|{$expires}", (string) $this->urlSigningKey);
        $this->audit($actor, 'document.link', 'document', $id, [
            'client_user_id' => (int) $doc['client_user_id'],
            'provider_id' => (int) $doc['provider_id'],
            'expires' => $expires,
        ]);

        return $this->ok([
            'url' => "/api/booking/documents/{$id}/download?expires={$expires}&signature={$signature}",
            'expires_at' => gmdate('Y-m-d H:i:s', $expires),
        ]);
    }

    /**
     * GET /api/booking/documents/{id}/download?expires=&signature= —
     * public signed-URL download. The HMAC signature is the capability;
     * expiry is enforced server-side.
     */
    private function downloadDocumentSigned(int $id, int $expires, string $signature): array
    {
        if ($this->urlSigningKey === null || $this->urlSigningKey === '') {
            return $this->error('Signed links are not configured.', 503);
        }
        if ($expires < time()) {
            return $this->error('This download link has expired.', 403);
        }
        $expected = hash_hmac('sha256', "{$id}|{$expires}", $this->urlSigningKey);
        if (! hash_equals($expected, $signature)) {
            return $this->error('Invalid download link.', 403);
        }
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }

        return $this->serveDocument($doc, ['role' => 'signed-url'], 'signed_url');
    }

    /**
     * Shared file-serving tail for bearer and signed downloads — audits
     * every successful fetch.
     *
     * @param  array<string, mixed>  $doc
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function serveDocument(array $doc, array $actor, string $via): array
    {
        $id = (int) $doc['id'];
        $path = $this->store->documentsDir().'/'.$doc['storage_path'];
        if (! is_file($path)) {
            return $this->error('Document file is missing.', 404);
        }

        $this->audit($actor, 'document.download', 'document', $id, [
            'client_user_id' => (int) $doc['client_user_id'],
            'provider_id' => (int) $doc['provider_id'],
            'via' => $via,
        ]);

        return [
            'status' => 200,
            'file' => ['path' => $path, 'mime' => (string) $doc['mime']],
            'body' => null,
        ];
    }

    /** @param array<string, mixed> $query */
    private function adminDocuments(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }
        $filters = ['provider_id' => $providerId, 'limit' => 500];
        if (isset($query['client_user_id']) && $query['client_user_id'] !== '') {
            $filters['client_user_id'] = (int) $query['client_user_id'];
        }
        $docs = $this->store->bookingDocuments($filters);
        $this->audit($actor, 'document.list', 'document', null, [
            'provider_id' => $providerId,
            'count' => count($docs),
        ]);

        return $this->ok(['documents' => array_map(
            $this->publicDocument(...),
            $docs
        )]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $files
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function uploadDocument(array $input, array $files, array $actor): array
    {
        $providerId = (int) ($input['provider_id'] ?? 0);
        if ($providerId <= 0 || $this->store->findBookingProvider($providerId) === null) {
            return $this->error('provider_id is required and must reference a provider.');
        }
        if (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }
        $clientUserId = isset($input['client_user_id']) && $input['client_user_id'] !== ''
            ? (int) $input['client_user_id'] : null;

        $file = $files['file'] ?? [];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return $this->error('No file uploaded.');
        }
        $mime = (string) ($file['type'] ?? '');
        $ext = self::DOCUMENT_MIMES[$mime] ?? null;
        $size = (int) ($file['size'] ?? 0);
        if ($ext === null || $size <= 0 || $size > self::DOCUMENT_MAX_BYTES
            || ! is_uploaded_file((string) $file['tmp_name'])) {
            return $this->error('Unsupported file type or size (max 15MB; PDF, image, text, Office docs).');
        }

        $filename = 'doc-'.bin2hex(random_bytes(8)).'.'.$ext;
        $dir = $this->store->documentsDir();
        if (! move_uploaded_file((string) $file['tmp_name'], $dir.'/'.$filename)) {
            return $this->error('Could not store the file.', 500);
        }

        $doc = $this->store->createBookingDocument([
            'provider_id' => $providerId,
            'client_user_id' => $clientUserId,
            'title' => trim((string) ($input['title'] ?? '')) !== ''
                ? trim((string) $input['title'])
                : (string) ($file['name'] ?? 'document'),
            'filename' => (string) ($file['name'] ?? $filename),
            'mime' => $mime,
            'size_bytes' => $size,
            'storage_path' => $filename,
            'shared_with_client' => ! empty($input['shared_with_client']),
            'uploaded_by' => $actor['user_id'] ?? null,
        ]);
        $this->audit($actor, 'document.upload', 'document', (int) $doc['id'], [
            'client_user_id' => $clientUserId,
            'provider_id' => $providerId,
        ]);

        return $this->ok(['document' => $this->publicDocument($doc)], 201);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function updateDocument(int $id, array $input, array $actor): array
    {
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }
        if (! $this->canManageDocument($doc, $actor)) {
            return $this->error('Forbidden.', 403);
        }
        $patch = array_intersect_key($input, array_flip(['title', 'client_user_id', 'shared_with_client']));
        $this->store->updateBookingDocument($id, $patch);
        $this->audit($actor, 'document.update', 'document', $id, [
            'client_user_id' => (int) $doc['client_user_id'],
            'provider_id' => (int) $doc['provider_id'],
            'fields' => array_keys($patch),
        ]);

        return $this->ok(['document' => $this->publicDocument($this->store->findBookingDocument($id))]);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function deleteDocument(int $id, array $actor): array
    {
        $doc = $this->store->findBookingDocument($id);
        if ($doc === null) {
            return $this->error('Document not found.', 404);
        }
        if (! $this->canManageDocument($doc, $actor)) {
            return $this->error('Forbidden.', 403);
        }
        $path = $this->store->documentsDir().'/'.$doc['storage_path'];
        if (is_file($path)) {
            unlink($path);
        }
        $this->audit($actor, 'document.delete', 'document', $id, [
            'client_user_id' => (int) $doc['client_user_id'],
            'provider_id' => (int) $doc['provider_id'],
        ]);
        $this->store->deleteBookingDocument($id);

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $doc */
    private function publicDocument(array $doc): array
    {
        $client = $doc['client_user_id'] !== null
            ? $this->store->findUser((int) $doc['client_user_id'])
            : null;

        return [
            'id' => (int) $doc['id'],
            'provider_id' => (int) $doc['provider_id'],
            'client_user_id' => $doc['client_user_id'] !== null ? (int) $doc['client_user_id'] : null,
            'client_name' => $client['name'] ?? null,
            'title' => $doc['title'],
            'filename' => $doc['filename'],
            'mime' => $doc['mime'],
            'size_bytes' => (int) $doc['size_bytes'],
            // Display-ready size for templates — WASM has no formatter.
            'size_label' => $this->sizeLabel((int) $doc['size_bytes']),
            'shared_with_client' => (bool) $doc['shared_with_client'],
            'created_at' => $doc['created_at'],
            'retention_until' => $doc['retention_until'] ?? null,
        ];
    }

    /** "1.4 MB" / "312 KB" / "87 B". */
    private function sizeLabel(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1).' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 0).' KB';
        }

        return $bytes.' B';
    }

    /** @param array<string, mixed> $query */
    private function clients(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }
        $appts = $this->store->bookingAppointments(['provider_id' => $providerId, 'limit' => 500]);
        $byClient = [];
        foreach ($appts as $a) {
            $cid = (int) $a['client_user_id'];
            if (! isset($byClient[$cid])) {
                $byClient[$cid] = [
                    'client_user_id' => $cid,
                    'name' => $this->store->findUser($cid)['name'] ?? 'Client #'.$cid,
                    'appointments' => 0,
                    'last_visit' => null,
                    'next_visit' => null,
                ];
            }
            $byClient[$cid]['appointments']++;
            if ($a['status'] === 'completed') {
                $byClient[$cid]['last_visit'] = max($byClient[$cid]['last_visit'] ?? '', (string) $a['starts_at']);
            }
            if (in_array($a['status'], ['booked', 'confirmed'], true)) {
                $next = (string) $a['starts_at'];
                if ($byClient[$cid]['next_visit'] === null || $next < $byClient[$cid]['next_visit']) {
                    $byClient[$cid]['next_visit'] = $next;
                }
            }
        }
        $tz = $this->providerTz($providerId);
        foreach ($byClient as &$c) {
            $intake = $this->store->bookingIntakeForClient((int) $c['client_user_id']);
            $c['intake_status'] = $intake['status'] ?? 'none';
            $c['intake_submitted_at'] = $intake['submitted_at'] ?? null;
            // Human dates for templates — the WASM side has no date
            // formatter, so labels ship precomputed (provider-local).
            $c['last_visit_label'] = $this->visitLabel($c['last_visit'], $tz);
            $c['next_visit_label'] = $this->visitLabel($c['next_visit'], $tz);
        }
        unset($c);
        usort($byClient, static fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $this->ok(['clients' => array_values($byClient)]);
    }

    /** Provider-local timezone for display labels; UTC fallback. */
    private function providerTz(?int $providerId): \DateTimeZone
    {
        $name = 'UTC';
        if ($providerId !== null && $providerId > 0) {
            $p = $this->store->findBookingProvider($providerId);
            $name = (string) ($p['timezone'] ?? '') ?: 'UTC';
        }
        try {
            return new \DateTimeZone($name);
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /** "Mar 4, 2026" from an ISO timestamp in $tz, or '—' when unset. */
    private function visitLabel(mixed $iso, ?\DateTimeZone $tz = null): string
    {
        if (! is_string($iso) || $iso === '') {
            return '—';
        }
        $ts = strtotime($iso);
        if ($ts === false) {
            return '—';
        }
        $dt = (new \DateTimeImmutable('@'.$ts))->setTimezone($tz ?? new \DateTimeZone('UTC'));

        return $dt->format('M j, Y');
    }

    // ------------------------------------------------------------------
    // Treatment notes — practitioner records; clients see client_summary only
    // ------------------------------------------------------------------

    /** Client view: only notes explicitly shared as client summaries. */
    private function myNotes(int $userId): array
    {
        $providerIds = $this->clientProviderIds($userId);
        if ($providerIds === []) {
            return $this->ok(['notes' => []]);
        }
        $notes = [];
        foreach ($providerIds as $pid) {
            foreach ($this->store->treatmentNotes([
                'provider_id' => $pid,
                'client_user_id' => $userId,
                'visibility' => 'client_summary',
                'limit' => 200,
            ]) as $n) {
                $notes[] = $this->publicNote($n);
            }
        }
        usort($notes, static fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        $this->audit(['user_id' => $userId, 'role' => 'client'], 'notes.client_view', 'note', null, [
            'client_user_id' => $userId,
            'count' => count($notes),
        ]);

        return $this->ok(['notes' => $notes]);
    }

    /** @param array<string, mixed> $query */
    private function adminNotes(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }
        $this->audit($actor, 'notes.list', 'note', null, [
            'provider_id' => $providerId,
            'client_user_id' => $query['client_user_id'] ?? null,
        ]);
        $filters = ['provider_id' => $providerId, 'limit' => 500];
        if (isset($query['client_user_id']) && $query['client_user_id'] !== '') {
            $filters['client_user_id'] = (int) $query['client_user_id'];
        }
        if (isset($query['appointment_id']) && $query['appointment_id'] !== '') {
            $filters['appointment_id'] = (int) $query['appointment_id'];
        }

        $notes = array_map(
            $this->publicNote(...),
            $this->store->treatmentNotes($filters)
        );

        // Per-note appointment pickers for templates — grouped by client,
        // labeled, with the note's current link pre-selected.
        $apptsByClient = [];
        foreach ($this->store->bookingAppointments(['provider_id' => $providerId, 'limit' => 500]) as $a) {
            $pa = $this->practitionerAppointment($a);
            $apptsByClient[(int) $a['client_user_id']][] = [
                'value' => (int) $a['id'],
                'label' => ($pa['when_label'] ?? '').' · '.($pa['client_name'] ?? ''),
                'selected' => false,
            ];
        }
        foreach ($notes as &$n) {
            $opts = [['value' => '', 'label' => 'No linked appointment', 'selected' => $n['appointment_id'] === null]];
            foreach ($apptsByClient[$n['client_user_id']] ?? [] as $o) {
                $o['selected'] = $n['appointment_id'] !== null && $o['value'] === $n['appointment_id'];
                $opts[] = $o;
            }
            $n['appointment_options'] = $opts;
        }
        unset($n);

        return $this->ok(['notes' => $notes]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function saveNote(array $input, ?int $id, array $actor): array
    {
        $existing = null;
        if ($id !== null) {
            $existing = $this->store->findTreatmentNote($id);
            if ($existing === null) {
                return $this->error('Note not found.', 404);
            }
        }
        $providerId = (int) ($input['provider_id'] ?? $existing['provider_id'] ?? 0);
        if ($providerId <= 0) {
            // Mirror adminNotes GET — default to the actor's provider so
            // collected form bodies don't have to carry provider_id.
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || $this->store->findBookingProvider($providerId) === null) {
            return $this->error('provider_id is required and must reference a provider.');
        }
        if (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }

        $clientUserId = (int) ($input['client_user_id'] ?? $existing['client_user_id'] ?? 0);
        if ($clientUserId <= 0 || $this->store->findUser($clientUserId) === null) {
            return $this->error('client_user_id is required and must reference a user.');
        }
        // The client must have (or have had) an appointment with this provider.
        $known = false;
        foreach ($this->store->bookingAppointments(['provider_id' => $providerId, 'client_user_id' => $clientUserId, 'limit' => 5]) as $a) {
            $known = true;
            break;
        }
        if (! $known && $id === null) {
            return $this->error('Client has no appointments with this provider.', 422);
        }

        $body = trim((string) ($input['body'] ?? $existing['body'] ?? ''));
        if ($body === '') {
            return $this->error('body is required.');
        }

        if ($id === null) {
            $note = $this->store->createTreatmentNote([
                'provider_id' => $providerId,
                'client_user_id' => $clientUserId,
                'appointment_id' => $input['appointment_id'] ?? null,
                'author_user_id' => $actor['user_id'] ?? null,
                'body' => $body,
                'visibility' => $input['visibility'] ?? 'practitioner',
            ]);
            $this->store->recordNoteRevision($note);
            $this->audit($actor, 'note.create', 'note', (int) $note['id'], [
                'client_user_id' => $clientUserId,
                'provider_id' => $providerId,
            ]);

            return $this->ok(['note' => $this->publicNote($note)], 201);
        }

        $patch = array_intersect_key($input, array_flip(['body', 'visibility', 'appointment_id', 'client_user_id']));
        // Collected forms send '' for the empty appointment option.
        if (array_key_exists('appointment_id', $patch) && ($patch['appointment_id'] === '' || $patch['appointment_id'] === null)) {
            $patch['appointment_id'] = null;
        }
        $this->store->updateTreatmentNote($id, $patch);
        $updated = $this->store->findTreatmentNote($id);
        if ($updated !== null) {
            $this->store->recordNoteRevision($updated);
        }
        $this->audit($actor, 'note.update', 'note', $id, [
            'client_user_id' => (int) $updated['client_user_id'],
            'provider_id' => (int) $updated['provider_id'],
            'fields' => array_keys($patch),
        ]);

        return $this->ok(['note' => $this->publicNote($this->store->findTreatmentNote($id))]);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function deleteNote(int $id, array $actor): array
    {
        $note = $this->store->findTreatmentNote($id);
        if ($note === null) {
            return $this->error('Note not found.', 404);
        }
        if (! $this->isProviderOwner((int) $note['provider_id'], $actor) && ! $this->isAdmin($actor)) {
            return $this->error('Forbidden.', 403);
        }
        $this->audit($actor, 'note.delete', 'note', $id, [
            'client_user_id' => (int) $note['client_user_id'],
            'provider_id' => (int) $note['provider_id'],
        ]);
        $this->store->deleteTreatmentNote($id);

        return $this->ok(['ok' => true]);
    }

    /** @param array<string, mixed> $note */
    private function publicNote(array $note): array
    {
        $client = $this->store->findUser((int) $note['client_user_id']);
        $appt = $note['appointment_id'] !== null
            ? $this->store->findBookingAppointment((int) $note['appointment_id'])
            : null;

        return [
            'id' => (int) $note['id'],
            'provider_id' => (int) $note['provider_id'],
            'client_user_id' => (int) $note['client_user_id'],
            'client_name' => $client['name'] ?? 'Client #'.$note['client_user_id'],
            'appointment_id' => $note['appointment_id'] !== null ? (int) $note['appointment_id'] : null,
            'appointment_starts_at' => $appt['starts_at'] ?? null,
            'body' => $note['body'],
            'visibility' => $note['visibility'],
            'created_at' => $note['created_at'],
            'updated_at' => $note['updated_at'],
            'retention_until' => $note['retention_until'] ?? null,
            // Display-ready date for templates — WASM has no formatter.
            'created_label' => $this->visitLabel(
                $note['created_at'] ?? null,
                $this->providerTz((int) ($note['provider_id'] ?? 0))
            ),
        ];
    }

    /**
     * Practitioner view of a client's intake form. The client must have an
     * appointment history with the resolved provider.
     *
     * @param  array<string, mixed>  $query
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function adminIntake(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        if ($providerId <= 0 || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }
        $clientUserId = (int) ($query['client_user_id'] ?? 0);
        if ($clientUserId <= 0) {
            return $this->error('client_user_id is required.');
        }
        $linked = $this->store->bookingAppointments([
            'provider_id' => $providerId,
            'client_user_id' => $clientUserId,
            'limit' => 1,
        ]);
        if ($linked === []) {
            return $this->error('Client has no appointments with this provider.', 404);
        }
        $client = $this->store->findUser($clientUserId);
        $this->audit($actor, 'intake.view', 'intake', null, [
            'client_user_id' => $clientUserId,
            'provider_id' => $providerId,
        ]);

        return $this->ok([
            'client_user_id' => $clientUserId,
            'client_name' => $client['name'] ?? 'Client #'.$clientUserId,
            'intake' => $this->publicIntake($this->store->bookingIntakeForClient($clientUserId)),
        ]);
    }

    /** `site.booking` config block for the request's site, or []. */
    private function siteBookingConfig(): array
    {
        if ($this->sites === null || $this->requestHost === null) {
            return [];
        }
        try {
            $config = $this->sites->forDomain($this->requestHost);
            $booking = $config['site']['booking'] ?? [];

            return is_array($booking) ? $booking : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** Whether this site requires policy acknowledgement at booking. */
    private function policyAckRequired(): bool
    {
        return ($this->siteBookingConfig()['require_policy_ack'] ?? false) === true;
    }

    /** Public path of the site's policies page, or null when absent. */
    private function policiesPageUrl(): ?string
    {
        $page = $this->policiesPage();

        return $page !== null ? (string) ($page['route'] ?? '/policies') : null;
    }

    /** @return array<string, mixed>|null */
    private function policiesPage(): ?array
    {
        if ($this->sites === null || $this->requestHost === null) {
            return null;
        }
        try {
            $config = $this->sites->forDomain($this->requestHost);
            foreach (($config['pages'] ?? []) as $page) {
                if (($page['slug'] ?? $page['path'] ?? null) === 'policies'
                    || ($page['path'] ?? null) === '/policies') {
                    return is_array($page) ? $page : null;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Content hash of the site's policies page — bumps automatically when
     * policy sections are edited, so intake submissions and booking
     * acknowledgements record exactly which version was accepted.
     */
    private function currentPolicyVersion(): ?string
    {
        $page = $this->policiesPage();

        return $page !== null ? 'polv_'.substr(sha1(json_encode($page)), 0, 12) : null;
    }

    /**
     * Append a health-record audit event. Never throws — auditing must not
     * break the request path.
     *
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     * @param  array<string, mixed>  $detail
     */
    private function audit(array $actor, string $action, string $recordType, ?int $recordId, array $detail = []): void
    {
        try {
            $this->store->recordAuditEvent([
                'actor_user_id' => $actor['user_id'] ?? null,
                'actor_role' => $actor['role'] ?? null,
                'action' => $action,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'client_user_id' => $detail['client_user_id'] ?? null,
                'provider_id' => $detail['provider_id'] ?? null,
                'detail' => array_diff_key($detail, array_flip(['client_user_id', 'provider_id'])),
            ]);
        } catch (\Throwable) {
            // Audit failures are logged nowhere sensitive — swallow.
        }
    }

    // ------------------------------------------------------------------
    // Authorization helpers
    // ------------------------------------------------------------------

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function isAdmin(array $actor): bool
    {
        return in_array($actor['role'] ?? '', ['admin', 'superAdmin'], true);
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    /**
     * Fully-rendered current-week availability grid for the template
     * widget: Sunday-first week in the provider timezone, 30-minute
     * paint cells (06:00-22:00), positioned block bars, plus normalized
     * block rows for the editors.
     *
     * @param  array<string, mixed>  $query
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function availabilityGrid(array $query, array $actor): array
    {
        $providerId = (int) ($query['provider_id'] ?? 0);
        if ($providerId <= 0) {
            $providerId = $this->actorProviderId($actor);
        }
        $provider = $providerId > 0 ? $this->store->findBookingProvider($providerId) : null;
        if ($provider === null || (! $this->isProviderOwner($providerId, $actor) && ! $this->isAdmin($actor))) {
            return $this->error('Forbidden.', 403);
        }

        try {
            $tz = new \DateTimeZone((string) ($provider['timezone'] ?? 'UTC'));
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }

        $today = new \DateTimeImmutable('now', $tz);
        $todayStr = $today->format('Y-m-d');
        // Sunday-first week containing today (w: 0=Sun..6=Sat), shifted by
        // an optional whole-week offset for editor navigation.
        $weekOffset = (int) ($query['week_offset'] ?? 0);
        $weekStart = $today->modify('-'.((int) $today->format('w')).' days')
            ->modify(($weekOffset >= 0 ? '+' : '').$weekOffset.' weeks');

        $blocks = array_map($this->publicBlock(...), $this->store->bookingBlocks($providerId));
        $services = array_map(
            fn (array $sv) => [
                'id' => (int) $sv['id'],
                'label' => (string) ($sv['name'] ?? ''),
                'slot_min' => ContentStore::serviceSlotMinutes($sv),
                'color' => $sv['color'] ?? null,
            ],
            $this->store->bookingServices($providerId)
        );

        $dayStartMin = 360;
        $dayEndMin = 1320;
        $pxPerHour = 44.0;
        $slotMin = 30;

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $day = $weekStart->modify("+{$i} days");
            $dateStr = $day->format('Y-m-d');
            $weekday = (int) $day->format('w');

            $cells = [];
            for ($m = $dayStartMin; $m < $dayEndMin; $m += $slotMin) {
                $cells[] = ['min' => $m, 'day' => (string) $i, 'date' => $dateStr];
            }

            $bars = [];
            foreach ($blocks as $b) {
                $isWeekly = ($b['weekday'] ?? null) !== null && $b['weekday'] !== '';
                $matches = $isWeekly
                    ? ((int) $b['weekday'] % 7) === $weekday
                    : (string) ($b['date'] ?? '') === $dateStr;
                if (! $matches) {
                    continue;
                }
                $bs = max($dayStartMin, (int) $b['start_min']);
                $be = min($dayEndMin, (int) $b['end_min']);
                if ($be <= $bs) {
                    continue;
                }
                $top = ($bs - $dayStartMin) / 60 * $pxPerHour;
                $height = ($be - $bs) / 60 * $pxPerHour;
                $bars[] = [
                    'id' => (int) $b['id'],
                    'kind_label' => $b['kind_label'],
                    'text' => $b['time_label'].($isWeekly ? ' weekly' : ''),
                    'bar_class' => ($b['kind'] ?? 'open') === 'off' ? 'avail-off' : 'avail-open',
                    'inactive' => ! ($b['active'] ?? true),
                    'style' => 'top:'.$top.'px;height:'.$height.'px;',
                ];
            }

            $days[] = [
                'date' => $dateStr,
                'dow_label' => self::WEEKDAY_NAMES[$weekday].' '.$day->format('j'),
                'is_today' => $dateStr === $todayStr,
                'cells' => $cells,
                'bars' => $bars,
            ];
        }

        $split = function (array $rows, bool $weekly): array {
            return array_values(array_map(
                fn (array $b) => $b + [
                    'edit_url' => '/booking/admin/blocks/'.(int) $b['id'],
                    'delete_url' => '/booking/admin/blocks/'.(int) $b['id'],
                ],
                array_filter($rows, function (array $b) use ($weekly): bool {
                    $isWeekly = ($b['weekday'] ?? null) !== null && $b['weekday'] !== '';

                    return $isWeekly === $weekly;
                })
            ));
        };

        return $this->ok([
            'provider_id' => $providerId,
            'week_label' => $weekStart->format('M j').' - '.$weekStart->modify('+6 days')->format('M j, Y'),
            'days' => $days,
            'date_blocks' => $split($blocks, false),
            'weekly_blocks' => $split($blocks, true),
            'weekdays' => array_map(
                fn (int $i) => [
                    'value' => (string) $i,
                    'label' => self::WEEKDAY_NAMES[$i],
                    'selected' => $i === ((int) $today->format('w')),
                ],
                range(0, 6)
            ),
            'kinds' => [
                ['value' => 'open', 'label' => '+ Hours'],
                ['value' => 'off', 'label' => 'Block'],
            ],
            'services' => $services,
        ]);
    }

    private function actorProviderId(array $actor): int
    {
        foreach ($this->store->bookingProviders(activeOnly: true) as $p) {
            if ((int) ($p['user_id'] ?? 0) === (int) ($actor['user_id'] ?? 0)) {
                return (int) $p['id'];
            }
        }

        return 0;
    }

    /** @param array{name?: string, user_id?: int|null, role?: string, kind?: string} $actor */
    private function isProviderOwner(int $providerId, array $actor): bool
    {
        $provider = $this->store->findBookingProvider($providerId);

        return $provider !== null
            && (int) ($provider['user_id'] ?? 0) === (int) ($actor['user_id'] ?? 0)
            && (int) ($actor['user_id'] ?? 0) > 0;
    }

    /**
     * @param  array<string, mixed>  $appt
     * @param  array{name?: string, user_id?: int|null, role?: string, kind?: string}  $actor
     */
    private function canSeeAppointment(array $appt, array $actor): bool
    {
        if ($this->isAdmin($actor)) {
            return true;
        }
        if ((int) $appt['client_user_id'] === (int) ($actor['user_id'] ?? 0)) {
            return true;
        }

        return $this->isProviderOwner((int) $appt['provider_id'], $actor);
    }

    // ------------------------------------------------------------------
    // Response shaping
    // ------------------------------------------------------------------

    private function publicProvider(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'timezone' => $p['timezone'],
        ];
    }

    private function publicService(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'provider_id' => (int) $s['provider_id'],
            'name' => $s['name'],
            'description' => $s['description'],
            'duration_min' => (int) $s['duration_min'],
            'reset_min' => (int) ($s['reset_min'] ?? 0),
            'notes_min' => (int) ($s['notes_min'] ?? 0),
            'slot_min' => ContentStore::serviceSlotMinutes($s),
            'price_cents' => $s['price_cents'] !== null ? (int) $s['price_cents'] : null,
            'color' => $s['color'],
            'active' => (int) ($s['active'] ?? 1) === 1,
        ];
    }

    // ------------------------------------------------------------------
    // Transactional email (booking confirmations, intake receipts,
    // reminders). Transport is env-driven via Trellis\Node\Mail\Mailer —
    // log driver in dev, SMTP (any provider / host relay) in production.
    // ------------------------------------------------------------------

    /**
     * Booking confirmation to the client (guest email or account email).
     * Skipped silently when no mailer is configured or the recipient
     * opted out of email.
     */
    private function sendBookingConfirmation(array $appt, ?array $guest, ?int $clientUserId): void
    {
        $recipient = $this->recipientFor($appt, $guest, $clientUserId);
        if ($recipient === null) {
            return;
        }
        [$email, $name] = $recipient;

        $provider = $this->store->findBookingProvider((int) $appt['provider_id']);
        $service = $appt['service_id'] !== null ? $this->store->findBookingService((int) $appt['service_id']) : null;
        $when = $this->whenLabel($appt['starts_at'] ?? null, $this->providerTz((int) ($appt['provider_id'] ?? 0)));
        $manageToken = (string) ($appt['manage_token'] ?? '');
        $siteUrl = $this->siteBaseUrl();

        $rows = '';
        if (($provider['name'] ?? null) !== null) {
            $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#666;">Provider</td><td>'.htmlspecialchars((string) $provider['name']).'</td></tr>';
        }
        if (($service['name'] ?? null) !== null) {
            $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#666;">Service</td><td>'.htmlspecialchars((string) $service['name']).'</td></tr>';
        }
        $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#666;">When</td><td>'.$when.'</td></tr>';
        if (($appt['price_cents'] ?? null) !== null) {
            $rows .= '<tr><td style="padding:4px 12px 4px 0;color:#666;">Price</td><td>$'.number_format(((int) $appt['price_cents']) / 100, 2).'</td></tr>';
        }

        $manageBlock = '';
        if ($manageToken !== '') {
            // Guests manage via the token link; members use their account.
            $manageHref = $clientUserId === null
                ? $siteUrl.'/book/manage/'.$manageToken
                : $siteUrl.'/account';
            $manageBlock = '<p style="margin:16px 0;">'
                .'<a href="'.htmlspecialchars($manageHref).'" style="display:inline-block;padding:10px 18px;background:#1a1a2e;color:#fff;text-decoration:none;border-radius:6px;">'
                .($clientUserId === null ? 'View or manage this appointment' : 'Manage in your account').'</a><br>'
                .'<span style="color:#888;font-size:12px;">Booking reference: <code>'.htmlspecialchars($manageToken).'</code></span></p>';
        }
        $paymentBlock = '';
        $paymentUrl = $this->paymentUrlFor($appt);
        if ($paymentUrl !== null) {
            $paymentBlock = '<p style="margin:16px 0;"><a href="'.htmlspecialchars($paymentUrl).'" style="display:inline-block;padding:10px 18px;background:#1a1a2e;color:#fff;text-decoration:none;border-radius:6px;">Pay for this appointment</a></p>';
        }

        $subject = 'Appointment confirmed — '.$when;
        $html = '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:0 auto;">'
            .'<h2 style="margin-bottom:4px;">Appointment confirmed</h2>'
            .'<p style="color:#444;">Hi '.htmlspecialchars($name).', your appointment is booked.</p>'
            .'<table style="border-collapse:collapse;margin:12px 0;">'.$rows.'</table>'
            .$manageBlock.$paymentBlock
            .'<p style="color:#888;font-size:13px;">If you need to change or cancel, use your account page or reply to this email.</p>'
            .'</div>';

        $this->mailer()?->send($email, $name, $subject, $html);
    }

    /** Intake form submitted — receipt to the client's account email. */
    private function sendIntakeReceipt(int $clientUserId): void
    {
        $user = $this->store->findUser($clientUserId);
        if ($user === null || ! $this->emailAllowed($user)) {
            return;
        }
        $email = (string) ($user['email'] ?? '');
        $name = (string) ($user['name'] ?? '');
        if ($email === '') {
            return;
        }

        $html = '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:0 auto;">'
            .'<h2 style="margin-bottom:4px;">Intake form received</h2>'
            .'<p style="color:#444;">Hi '.htmlspecialchars($name).', we received your intake form. '
            .'Your practitioner will review it before your appointment.</p>'
            .'<p style="color:#888;font-size:13px;">You can update it any time before your visit from your account page.</p>'
            .'</div>';

        $this->mailer()?->send($email, $name, 'Intake form received', $html);
    }

    /**
     * Send reminders for appointments starting within the next
     * `reminder_hours` (site.booking config, default 24). Called from the
     * Kernel housekeeping tick and `php artisan booking:reminders`.
     *
     * @return int number of reminders sent
     */
    public function sendDueReminders(): int
    {
        if ($this->mailer() === null) {
            return 0;
        }
        $bookingCfg = $this->siteBookingConfig();
        $hours = max(1, min(168, (int) ($bookingCfg['reminder_hours'] ?? 24)));
        $sent = 0;
        $now = time();
        $horizon = gmdate('Y-m-d H:i:s', $now + $hours * 3600);

        foreach ($this->store->bookingAppointmentsDueForReminder($horizon) as $appt) {
            $recipient = $this->recipientFor($appt, null, $appt['client_user_id'] !== null ? (int) $appt['client_user_id'] : null);
            if ($recipient === null) {
                $this->store->markBookingReminderSent((int) $appt['id']);

                continue;
            }
            [$email, $name] = $recipient;
            $provider = $this->store->findBookingProvider((int) $appt['provider_id']);
            $when = $this->whenLabel($appt['starts_at'] ?? null, $this->providerTz((int) ($appt['provider_id'] ?? 0)));

            $html = '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:0 auto;">'
                .'<h2 style="margin-bottom:4px;">Appointment reminder</h2>'
                .'<p style="color:#444;">Hi '.htmlspecialchars($name).', this is a reminder about your upcoming appointment.</p>'
                .'<table style="border-collapse:collapse;margin:12px 0;">'
                .'<tr><td style="padding:4px 12px 4px 0;color:#666;">When</td><td>'.$when.'</td></tr>'
                .(($provider['name'] ?? null) !== null
                    ? '<tr><td style="padding:4px 12px 4px 0;color:#666;">Provider</td><td>'.htmlspecialchars((string) $provider['name']).'</td></tr>'
                    : '')
                .'</table>'
                .'<p style="color:#888;font-size:13px;">Need to reschedule? Use your <a href="'.$this->siteBaseUrl().'/account">account page</a>.</p>'
                .'</div>';

            if ($this->mailer()?->send($email, $name, 'Appointment reminder — '.$when, $html) === true) {
                $sent++;
            }
            $this->store->markBookingReminderSent((int) $appt['id']);
        }

        return $sent;
    }

    /**
     * Resolve [email, name] for an appointment's client — guest fields
     * for guests, the user record for members — honouring the user's
     * email preference. Returns null when there is nobody to email.
     *
     * @param  array<string, mixed>  $appt
     * @param  array{name?: string, email?: string}|null  $guest
     * @return array{0: string, 1: string}|null
     */
    private function recipientFor(array $appt, ?array $guest, ?int $clientUserId): ?array
    {
        if ($clientUserId !== null) {
            $user = $this->store->findUser($clientUserId);
            if ($user === null || ! $this->emailAllowed($user)) {
                return null;
            }
            $email = (string) ($user['email'] ?? '');

            return $email !== '' ? [$email, (string) ($user['name'] ?? '')] : null;
        }

        $email = trim((string) ($appt['guest_email'] ?? $guest['email'] ?? ''));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return [$email, (string) ($appt['guest_name'] ?? $guest['name'] ?? '')];
    }

    /** Registered users can opt out of email in notification prefs. */
    private function emailAllowed(array $user): bool
    {
        $prefs = $user['preferences'] ?? null;
        if (is_string($prefs)) {
            $prefs = json_decode($prefs, true);
        }
        if (! is_array($prefs)) {
            return true;
        }

        return ($prefs['email_enabled'] ?? true) !== false
            && ($prefs['email_enabled'] ?? 1) !== 0;
    }

    private function mailer(): ?Mailer
    {
        return $this->mailer;
    }

    /**
     * External payment link for an appointment, when the site configures
     * one: site.booking.payment_url supports {manage_token},
     * {appointment_id} and {starts_at} placeholders. This is the payment
     * adapter seam — provider choice (Stripe/Square/…) lands here later.
     *
     * @param  array<string, mixed>  $appt
     */
    private function paymentUrlFor(array $appt): ?string
    {
        $url = $this->siteBookingConfig()['payment_url'] ?? null;
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $url = strtr(trim($url), [
            '{manage_token}' => (string) ($appt['manage_token'] ?? ''),
            '{appointment_id}' => (string) (int) ($appt['id'] ?? 0),
            '{starts_at}' => (string) ($appt['starts_at'] ?? ''),
        ]);

        return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    private function siteBaseUrl(): string
    {
        return $this->requestHost !== null && $this->requestHost !== ''
            ? 'https://'.$this->requestHost
            : 'http://localhost';
    }

    /** @param array<string, mixed> $a */
    private function clientAppointment(array $a): array
    {
        $service = $a['service_id'] !== null ? $this->store->findBookingService((int) $a['service_id']) : null;

        return [
            'id' => (int) $a['id'],
            'provider_id' => (int) $a['provider_id'],
            'service_id' => $a['service_id'] !== null ? (int) $a['service_id'] : null,
            'service_name' => $service['name'] ?? null,
            'starts_at' => $a['starts_at'],
            'ends_at' => $a['ends_at'],
            'status' => $a['status'],
            'price_cents' => $a['price_cents'] !== null ? (int) $a['price_cents'] : null,
            'intake_status' => $a['intake_status'],
            'policy_version' => $a['policy_version'] ?? null,
            'policy_acknowledged_at' => $a['policy_acknowledged_at'] ?? null,
        ];
    }

    /** @param array<string, mixed> $a */
    private function practitionerAppointment(array $a): array
    {
        $client = $this->store->findUser((int) $a['client_user_id']);
        $service = $a['service_id'] !== null ? $this->store->findBookingService((int) $a['service_id']) : null;
        $provider = $this->store->findBookingProvider((int) $a['provider_id']);

        $guestName = $a['guest_name'] ?? null;
        $guestEmail = $a['guest_email'] ?? null;

        return $this->clientAppointment($a) + [
            'client_user_id' => $a['client_user_id'] !== null ? (int) $a['client_user_id'] : null,
            'is_guest' => $a['client_user_id'] === null,
            'client_name' => $client['name'] ?? ($guestName !== null && $guestName !== '' ? $guestName : 'Guest'),
            'client_email' => $client['email'] ?? ($guestEmail !== null && $guestEmail !== '' ? $guestEmail : null),
            'provider_name' => $provider['name'] ?? null,
            'service_name' => $service['name'] ?? null,
            'manage_token' => $a['manage_token'],
            'notes' => $a['notes'],
            'created_at' => $a['created_at'],
            // Display-ready fields for server-driven templates — the
            // WASM side has no date formatter.
            'when_label' => $this->whenLabel(
                $a['starts_at'] ?? null,
                $this->providerTz((int) ($a['provider_id'] ?? 0))
            ),
            'intake_label' => match ($a['intake_status'] ?? 'none') {
                'submitted', 'waived' => 'intake ✓',
                'required' => 'intake pending',
                default => '',
            },
        ];
    }

    /** "Mar 4 · 2:30pm" from an ISO timestamp in $tz, or the raw value. */
    private function whenLabel(mixed $iso, ?\DateTimeZone $tz = null): string
    {
        if (! is_string($iso) || $iso === '') {
            return '—';
        }
        $ts = strtotime($iso);
        if ($ts === false) {
            return $iso;
        }
        $dt = (new \DateTimeImmutable('@'.$ts))->setTimezone($tz ?? new \DateTimeZone('UTC'));

        return $dt->format('M j').' · '.$dt->format('g:ia');
    }

    private function publicIntake(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'status' => $row['status'],
            'payload' => $row['payload'] !== null ? json_decode((string) $row['payload'], true) : null,
            'submitted_at' => $row['submitted_at'],
            'policy_version' => $row['policy_version'] ?? null,
            'retention_until' => $row['retention_until'] ?? null,
        ];
    }

    /** @return array{status: int, body: mixed} */
    private function ok(mixed $body, int $status = 200): array
    {
        return ['status' => $status, 'body' => $body];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(string $message, int $status = 400): array
    {
        return ['status' => $status, 'body' => ['error' => $message]];
    }
}
