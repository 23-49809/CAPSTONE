<?php
declare(strict_types=1);

require_once __DIR__ . '/prototype.php';

$page = sa_internal_bootstrap();
$user = $page['user'] ?? null;
$roleById = [2 => 'staff', 3 => 'admin', 4 => 'head'];
$toAccount = static function (array $account) use ($roleById): array {
    $roleId = (int) ($account['role_id'] ?? 0);
    return [
        'id' => (string) ($account['id'] ?? ''),
        'fullName' => (string) ($account['name'] ?? ''),
        'username' => (string) ($account['username'] ?? ''),
        'email' => (string) ($account['email'] ?? ''),
        'contact' => (string) ($account['contact_number'] ?? ''),
        'position' => (string) ($account['position_title'] ?? $account['role'] ?? ''),
        'role' => $roleById[$roleId] ?? 'staff',
        'status' => strtolower((string) ($account['status'] ?? 'Inactive')),
        'dateCreated' => substr((string) ($account['created_at'] ?? ''), 0, 10),
    ];
};

$page['session'] = $user ? ['username' => (string) $user['username']] : null;
$page['accounts'] = array_map(
    $toAccount,
    $page['accounts'] ?? ($user ? [$user] : [])
);
$page['archivedAccounts'] = array_map($toAccount, $page['archives'] ?? []);
$page['docRequests'] = [];
$page['landRequests'] = [];
// Full submitted details and the uploaded-file list are sent to staff only
// (the only role with the request pages). Files are opened through
// request-file.php by document ID + reference; storage paths never leave PHP.
$isStaffViewer = $user && (int) $user['role_id'] === 2;
$documentsByRequest = [];
$filesByRequest = [];
foreach ($page['documents'] ?? [] as $document) {
    $filesByRequest[(int) $document['request_id']][] = [
        'docId' => (int) $document['id'],
        'key' => (string) $document['doc_key'],
        'label' => (string) $document['label'],
        'name' => (string) ($document['original_name'] ?? ''),
        'mime' => (string) ($document['mime_type'] ?? ''),
        'size' => $document['file_size'] === null ? null : (int) $document['file_size'],
        'status' => (string) ($document['file_status'] ?? 'missing'),
        // False when an uploaded original cannot be opened (missing from storage, unsupported type).
        'available' => (bool) ($document['file_available'] ?? false),
        'validation' => ucfirst(strtolower((string) ($document['validation_status'] ?? 'pending'))),
        // The ID type the applicant selected (front side of an ID only): their statement, not verified.
        // A stored value that is not one of the registry's types is never shown (label and code null).
        'idTypeHint' => DocumentRequirements::idTypeHintLabel($document['id_type_hint'] ?? null),
        'idTypeHintCode' => DocumentRequirements::idTypeHintLabel($document['id_type_hint'] ?? null) === null ? null : (string) $document['id_type_hint'],
        // Stored under the National-ID-only rule (by its label): the automatic check's ID type is then
        // compared with the National ID, as a warning for Staff. Earlier requests accepted any government ID.
        'nationalIdOnly' => DocumentRequirements::isNationalIdLabel((string) ($document['label'] ?? '')),
        // Stored under the current rule: the ID type must be one of DocumentRequirements::ACCEPTED_ID_TYPES.
        'validIdOnly' => DocumentRequirements::isValidIdLabel((string) ($document['label'] ?? '')),
    ];
    $validation = strtolower((string) ($document['validation_status'] ?? 'pending'));
    $documentsByRequest[(int) $document['request_id']][] = [
        'name' => (string) $document['label'],
        'submitted' => ($document['file_status'] ?? 'missing') === 'missing' ? 'Missing' : 'Submitted',
        'validation' => match ($validation) {
            'valid' => 'Valid',
            'invalid' => 'Invalid',
            default => 'Pending Review',
        },
        'remarks' => (string) ($document['remarks'] ?? ''),
    ];
}
$requestByReference = [];
foreach ($page['requests'] ?? [] as $request) {
    $requestId = (int) $request['id'];
    $reference = (string) $request['reference_no'];
    $record = [
        'id' => $reference,
        'flow' => (string) $request['flow'],
        'requestId' => $requestId,
        'applicant' => trim((string) $request['first_name'] . ' ' .
            (string) ($request['middle_name'] ?? '') . ' ' . (string) $request['last_name']),
        'barangay' => (string) $request['barangay'],
        'docType' => (string) ($request['document_type'] ?? ''),
        'purpose' => (string) $request['purpose'],
        'transferType' => (string) ($request['transfer_type'] ?? ''),
        'tctNo' => (string) $request['arp_number'],
        'submitted' => (string) $request['created_at'],
        'status' => (string) $request['status'],
        'processingStartedAt' => $request['processing_started_at'] === null
            ? null : (string) $request['processing_started_at'],
        'processingStartedEpoch' => $request['processing_started_epoch'] === null
            ? null : (int) $request['processing_started_epoch'],
        'processingCompletedAt' => $request['processing_completed_at'] === null
            ? null : (string) $request['processing_completed_at'],
        'processingCompletedEpoch' => $request['processing_completed_epoch'] === null
            ? null : (int) $request['processing_completed_epoch'],
        'processingDurationSeconds' => $request['processing_duration_seconds'] === null
            ? null : (int) $request['processing_duration_seconds'],
        'processingStaffId' => $request['processing_staff_id'] === null
            ? null : (int) $request['processing_staff_id'],
        'processingStaffName' => $request['processing_staff_name'] === null
            ? null : (string) $request['processing_staff_name'],
        // A document of a multi-document application: the application reference and its place in it.
        'applicationRef' => isset($request['application_reference']) ? (string) $request['application_reference'] : null,
        'itemNo' => isset($request['item_no']) ? (int) $request['item_no'] : null,
        'itemCount' => isset($request['item_count']) ? (int) $request['item_count'] : null,
        'checklist' => $documentsByRequest[$requestId] ?? [],
        'history' => [],
    ];
    if ($isStaffViewer) {
        $clientAccount = trim((string) ($request['client_first_name'] ?? '') . ' ' . (string) ($request['client_last_name'] ?? ''));
        $record['details'] = [
            'firstName' => (string) $request['first_name'],
            'middleName' => (string) ($request['middle_name'] ?? ''),
            'lastName' => (string) $request['last_name'],
            'contact' => (string) ($request['contact_number'] ?? ''),
            'email' => (string) ($request['email'] ?? ''),
            'addressLine' => (string) ($request['address_line'] ?? ''),
            'city' => (string) ($request['city'] ?? ''),
            'province' => (string) ($request['province'] ?? ''),
            'zip' => (string) ($request['zip_code'] ?? ''),
            'arpNumber' => (string) ($request['arp_number'] ?? ''),
            'propertyAddress' => (string) ($request['property_address'] ?? ''),
            'barangay' => (string) ($request['barangay'] ?? ''),
            'isOwner' => (bool) $request['is_owner'],
            'documentType' => (string) ($request['document_type'] ?? ''),
            'transferType' => (string) ($request['transfer_type'] ?? ''),
            'purpose' => (string) ($request['purpose'] ?? ''),
            'clientAccount' => $clientAccount !== '' ? $clientAccount : null,
        ];
        $record['files'] = $filesByRequest[$requestId] ?? [];
        // AI document check for this request (null when none has been queued).
        $record['ai'] = $page['ai_verifications'][$requestId] ?? null;
        if (is_array($record['ai'])) {
            $record['ai']['idFrontReview'] = IdFrontReview::staffView(
                (array) ($record['ai']['documents'] ?? []),
                IdFrontReview::form($record['details']),
                (bool) $request['is_owner']
            );
            // Defense in depth: remove any legacy OCR transcript from the Staff page payload.
            foreach ($record['ai']['documents'] as &$reviewDocument) {
                if (is_array($reviewDocument)) {
                    unset($reviewDocument['id_front_ocr_text']);
                }
            }
            unset($reviewDocument);
        }
        // Whether the AI check may run for this request; when not, why (Staff only).
	// Whether the AI check may run for this request; when not, why (Staff only).
        $record['aiEligibility'] = $page['ai_eligibility'][$requestId]
            ?? ['eligible' => false, 'reason' => AiVerification::INELIGIBLE_NOT_ENABLED, 'effectiveFrom' => null];
    }
    $requestByReference[$reference] = $record;
    if ($request['flow'] === 'docreq') {
        $page['docRequests'][] = $record;
    } else {
        $page['landRequests'][] = $record;
    }
}
foreach ($page['notifications'] ?? [] as $notification) {
    $reference = (string) ($notification['reference_no'] ?? '');
    if (isset($requestByReference[$reference])) {
        $requestByReference[$reference]['history'][] = [
            'status' => (string) $notification['status'],
            'message' => (string) ($notification['message'] ?? ''),
            'when' => (string) $notification['created_at'],
        ];
    }
}
foreach (['docRequests', 'landRequests'] as $requestList) {
    foreach ($page[$requestList] as &$request) {
        $request['history'] = $requestByReference[$request['id']]['history'] ?? [];
    }
    unset($request);
}
$page['announcements'] = array_map(static function (array $announcement): array {
    return [
        'id' => (string) $announcement['id'],
        'title' => (string) $announcement['title'],
        'content' => (string) ($announcement['body'] ?? ''),
        'datePosted' => substr((string) ($announcement['created_at'] ?? ''), 0, 10),
        'postedBy' => (string) ($announcement['author'] ?? ''),
        'postTo' => (string) ($announcement['audience'] ?? 'both'),
        'status' => (string) ($announcement['status'] ?? 'Draft'),
        'scheduledAt' => $announcement['scheduled_at'] ?? null,
        'publishedAt' => $announcement['published_at'] ?? null,
        'staffExpiresAt' => $announcement['staff_expires_at'] ?? null,
        'clientExpiresAt' => $announcement['client_expires_at'] ?? null,
    ];
}, $page['announcements'] ?? []);
$page['serverNow'] = sa_manila_now();
// Staff see only the internal announcements that are live; Head and Admin manage the full list.
if ($user && !in_array((int) $user['role_id'], [3, 4], true)) {
    $page['announcements'] = array_map(static function (array $announcement): array {
        return [
            'id' => (string) $announcement['id'],
            'title' => (string) $announcement['title'],
            'content' => (string) $announcement['body'],
            'datePosted' => (string) $announcement['start_date'],
            'postedBy' => (string) $announcement['author'],
            'postTo' => (string) $announcement['audience'],
            'status' => (string) $announcement['status'],
            'scheduledAt' => $announcement['scheduled_at'] ?? null,
            'publishedAt' => $announcement['published_at'] ?? null,
            'staffExpiresAt' => $announcement['expires_at'] ?? null,
        ];
    }, sa_visible_announcements(
        'staff',
        'id, title, body, author, audience, start_date, status, scheduled_at, published_at'
    ));
}
$page['reports'] = [];
$reportDate = date('Y-m-d');
$documentRequests = $page['docRequests'];
$landRequests = $page['landRequests'];
$allRequests = array_merge($documentRequests, $landRequests);
$reportStats = static function (array $requests): array {
    $completed = count(array_filter($requests, static fn(array $request): bool =>
        in_array($request['status'], ['Approved', 'Out for Release', 'Released'], true)
    ));
    $rejected = count(array_filter($requests, static fn(array $request): bool =>
        $request['status'] === 'Rejected'
    ));
    $timedOut = count(array_filter($requests, static fn(array $request): bool =>
        $request['status'] === 'Timed Out'
    ));
    $durations = array_values(array_filter(
        array_column($requests, 'processingDurationSeconds'),
        static fn(mixed $duration): bool => $duration !== null
    ));
    $assigned = count(array_filter(
        $requests,
        static fn(array $request): bool => $request['processingStaffId'] !== null
    ));
    return [
        'total' => count($requests),
        'completed' => $completed,
        'pending' => count($requests) - $completed - $rejected - $timedOut,
        'rejected' => $rejected,
        'timedOut' => $timedOut,
        'assigned' => $assigned,
        'unassigned' => count($requests) - $assigned,
        'completedWithDuration' => count($durations),
        'averageDurationSeconds' => $durations === []
            ? null : (int) round(array_sum($durations) / count($durations)),
        'requestDetails' => array_map(static fn(array $request): array => [
            'reference' => $request['id'],
            'applicant' => $request['applicant'],
            'status' => $request['status'],
            'assignedProcessor' => $request['processingStaffId'] === null
                ? null : (string) ($request['processingStaffName'] ?? 'Staff account #' . $request['processingStaffId']),
            'assignedProcessorId' => $request['processingStaffId'],
            'startedAt' => $request['processingStartedAt'],
            'completedAt' => $request['processingCompletedAt'],
            'durationSeconds' => $request['processingDurationSeconds'],
        ], $requests),
    ];
};
$requirementCounts = ['checked' => 0, 'complete' => 0, 'incomplete' => 0, 'invalid' => 0];
$barangayCounts = [];
foreach ($allRequests as $request) {
    $checklist = $request['checklist'];
    $hasMissing = count(array_filter($checklist, static fn(array $item): bool => $item['submitted'] === 'Missing')) > 0;
    $hasInvalid = count(array_filter($checklist, static fn(array $item): bool => $item['validation'] === 'Invalid')) > 0;
    if ($checklist !== []) {
        $requirementCounts['checked']++;
        if ($hasInvalid) {
            $requirementCounts['invalid']++;
        } elseif ($hasMissing) {
            $requirementCounts['incomplete']++;
        } else {
            $requirementCounts['complete']++;
        }
    }
    $barangayCounts[$request['barangay']] = ($barangayCounts[$request['barangay']] ?? 0) + 1;
}
arsort($barangayCounts);
$topBarangay = (string) (array_key_first($barangayCounts) ?? '—');
// Document Request Summary headline figures come from the whole database, not from the latest 500 requests
// this page loads: Applications = every request_applications record plus every Document Request without
// one (an older or single-document request); Individual Document Requests = every Document Request.
// (The status rows below them still describe the loaded requests, as before.)
$documentStats = $reportStats($documentRequests);
if ($user) {
    $countOf = static fn (string $sql): int => (int) sa_db()->query($sql)->fetchColumn();
    $documentStats['total'] = $countOf("SELECT COUNT(*) FROM requests WHERE flow = 'docreq'");
    $documentStats['applications'] = sa_applications_available()
        ? $countOf("SELECT COUNT(*) FROM requests WHERE flow = 'docreq' AND application_id IS NULL")
            + $countOf("SELECT COUNT(*) FROM request_applications a WHERE EXISTS (SELECT 1 FROM requests r WHERE r.application_id=a.id AND r.flow='docreq')")
        : $documentStats['total'];
    $landRequestsStats=$reportStats($landRequests);
    $landRequestsStats['applications'] = $landRequestsStats['total'];
} else {
    $landRequestsStats=$reportStats($landRequests);
}
$page['reports'] = [
    ['id' => 'RPT-DOC', 'title' => 'Document Request Summary', 'type' => 'document', 'dateGenerated' => $reportDate, 'stats' => $documentStats],
    ['id' => 'RPT-LAND', 'title' => 'Land Transfer Summary', 'type' => 'land-transfer', 'dateGenerated' => $reportDate, 'stats' => $landRequestsStats],
    ['id' => 'RPT-REQ', 'title' => 'Requirement Checker Results', 'type' => 'requirement', 'dateGenerated' => $reportDate, 'stats' => $requirementCounts],
    ['id' => 'RPT-SUM', 'title' => 'Barangay Request Breakdown', 'type' => 'summary', 'dateGenerated' => $reportDate, 'stats' => [
        'barangays' => count($barangayCounts),
        'topBarangay' => $topBarangay,
        'topCount' => (int) ($barangayCounts[$topBarangay] ?? 0),
    ]],
];
$page['adminProcessingStats'] = [
    'documents' => $reportStats($documentRequests),
    'landTransfers' => $reportStats($landRequests),
];
$page['timeLogs'] = [];
$page['notifs'] = array_map(static function (array $notification): array {
    $clientName = trim((string) ($notification['client_name'] ?? ''));
    $actor = (string) ($notification['actor'] ?? '');
    $isEmail = in_array($actor, ['email', 'auto_email'], true);
    $automatic = in_array($actor, ['auto_sms', 'auto_email'], true);
    return [
        'id' => (string) ($notification['id'] ?? ''),
        'requestRef' => (string) ($notification['reference_no'] ?? ''),
        'clientName' => $clientName !== '' ? $clientName : 'Client information unavailable',
        'category' => trim((string) ($notification['sms_category'] ?? '')) ?: 'Request Status Update',
        'message' => (string) ($notification['message'] ?? ''),
        'sentBy' => $automatic ? 'Automatic confirmation'
            : (trim((string) ($notification['sent_by_name'] ?? '')) ?: ($actor !== '' ? $actor : 'system')),
        // Actors 'email' (staff) and 'auto_email' (submission confirmation) mark an email;
        // everything else is SMS or a status entry.
        'channel' => $isEmail ? 'Email' : 'SMS',
        // Masked destination; empty for status entries, which go nowhere.
        'destination' => (string) ($notification['destination'] ?? ''),
        // NULL = saved before IPROG sending existed (no SMS status).
        'deliveryStatus' => match ((string) ($notification['delivery_status'] ?? '')) {
            // IPROG accepting an SMS is not proof it was delivered.
            'sent' => $isEmail ? 'Sent' : 'Accepted',
            'failed' => 'Failed',
            'pending' => 'Pending',
            default => 'Recorded',
        },
        // IPROG's message ID and the status it reported once after accepting (SMS only;
        // empty before database update 20261113). Neither is proof of delivery.
        'providerId' => (string) ($notification['provider_message_id'] ?? ''),
        'providerStatus' => (string) ($notification['provider_status'] ?? ''),
        'sentAt' => (string) ($notification['created_at'] ?? ''),
    ];
}, $page['notifications'] ?? []);
$page['todayClock'] = [];

$requestedView = (string) ($_GET['view'] ?? 'dashboard');
$allowedViews = [
    'dashboard', 'staff-accounts', 'archived-accounts', 'create-account',
    'staff-info', 'profile', 'announcements', 'reports', 'timestamp',
    'document-requests', 'land-transfer-requests', 'document-check', 'requirement-results',
    'notifications',
];
if (!in_array($requestedView, $allowedViews, true)) {
    $requestedView = 'dashboard';
}
$page['view'] = $user ? $requestedView : 'dashboard';
$page['sidebarOpen'] = false;
$page['modal'] = null;
$page['confirm'] = null;
$page['toasts'] = [];
$page['search'] = [
    'staffAccounts' => '',
    'docRequests' => '',
    'landRequests' => '',
    'reqResults' => '',
    'docCheck' => '',
    'reports' => '',
    'announcements' => '',
];
$page['filters'] = [
    'staffAccountsStatus' => 'all',
    'docStatus' => 'all',
    'landStatus' => 'all',
    'reqResult' => 'all',
    'docCheck' => 'attention',
    'reportType' => 'all',
    'annStatus' => 'all',
];
$page['pages'] = [];

// Already attached to each Staff request record above; not sent a second time.
unset($page['ai_verifications'], $page['ai_eligibility']);

// The raw rows were only needed to build the lists above; the page never uses
// them, so they are not sent. Contact details are already absent for roles
// other than Staff (sa_internal_bootstrap), and are only ever sent to Staff.
unset($page['requests'], $page['documents'], $page['notifications'], $page['archives'], $page['audit_logs']);

sa_emit_prototype('smart-assess-internal.html', $page, 'internal');
