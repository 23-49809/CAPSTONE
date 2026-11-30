<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/drafts.php';
require_once __DIR__ . '/terms-acceptance.php';
// Server-side document requirements, file types and size limit for every upload.
require_once dirname(__DIR__) . '/app/services/DocumentRequirements.php';
// Only for OcrService::MAX_IMAGE_PIXELS, so uploads and OCR share one image size limit.
require_once dirname(__DIR__) . '/app/services/OcrService.php';

/** Short random reference shown to the user and written to the log, so a
 *  reported error can be matched to its diagnostic entry. */
function sa_request_ref(): string
{
    static $ref = null;
    return $ref ??= strtoupper(bin2hex(random_bytes(3)));
}

/** Append one JSON line per failed API call to logs/api-errors.log (outside
 *  the web root). Records field NAMES only; never values, tokens or passwords. */
function sa_log_api_failure(int $status, string $action, Throwable $exception, ?array $data): void
{
    $cookieName = session_name();
    $cookieSid = (string) ($_COOKIE[$cookieName] ?? '');
    $entry = [
        'time' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s'),
        'ref' => sa_request_ref(),
        'status' => $status,
        'action' => $action !== '' ? $action : 'unknown',
        // Database messages can quote submitted values (for example "Duplicate
        // entry '<email>'"), so for those only the SQLSTATE below is logged.
        'error' => $exception instanceof PDOException ? 'Database error' : $exception->getMessage(),
        'session' => [
            'cookie_sent' => $cookieSid !== '',
            'cookie_matches_session' => $cookieSid !== '' && $cookieSid === session_id(),
            'internal_user_id' => isset($_SESSION['sa_internal_id']) ? (int) $_SESSION['sa_internal_id'] : null,
            'client_user_id' => isset($_SESSION['sa_client_id']) ? (int) $_SESSION['sa_client_id'] : null,
            'csrf_sent' => is_array($data) && isset($data['csrf']) && $data['csrf'] !== '',
        ],
        'fields' => is_array($data) ? array_values(array_diff(array_keys($data), ['csrf', 'password'])) : [],
    ];
    if (!($exception instanceof SaHttpException)) {
        $entry['exception'] = get_class($exception);
        $entry['where'] = basename($exception->getFile()) . ':' . $exception->getLine();
        if ($exception instanceof PDOException) {
            $entry['sqlstate'] = (string) $exception->getCode();
        }
    }
    $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $dir = dirname(__DIR__) . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if ($line === false || @file_put_contents($dir . '/api-errors.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        error_log('[SMART_ASSESS] ' . ($line ?: 'unloggable API failure'));
    }
}

/** Safe, actionable text for exceptions that carry no specific message. */
function sa_default_error_message(int $status): string
{
    return match ($status) {
        400 => 'The request was not sent correctly. Reload the page and try again.',
        401 => 'Sign-in failed or your session has ended. Check your details and sign in again.',
        403 => 'You are not allowed to do this, or this page is out of date. Reload the page and try again.',
        404 => 'That item no longer exists or this action is not available. Reload the page and try again.',
        405 => 'The request was not sent correctly. Reload the page and try again.',
        413 => 'The upload is too large.',
        422 => 'Some information is missing or invalid. Check the form and try again.',
        default => 'The server could not complete this request.',
    };
}

function sa_request_data(): array
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'POST') {
        throw new SaHttpException(405);
    }

    if (str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data')) {
        if ($_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new SaHttpException(
                413,
                'The upload request exceeds the PHP server limit. Restart PHP with upload_max_filesize=5M and post_max_size=50M.'
            );
        }
        $data = [];
        if (isset($_POST['payload'])) {
            $decoded = json_decode((string) $_POST['payload'], true);
            if (!is_array($decoded)) {
                throw new SaHttpException(400);
            }
            $data = $decoded;
        }
        foreach ($_POST as $key => $value) {
            if ($key !== 'payload' && !array_key_exists($key, $data)) {
                $data[$key] = $value;
            }
        }
        return $data;
    }

    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($decoded)) {
        throw new SaHttpException(400);
    }
    return $decoded;
}

// Rejection reasons Staff choose when telling a client why a request was rejected. Each list
// follows that request type's requirements; a reason only applies to its own request type.
const SA_DOCREQ_REJECTION_CATEGORIES = [
    'Invalid or Missing Government ID',
    'Incomplete Request Details',
    'Missing Property Information',
    'Missing Authorization Documents',
];
const SA_LANDTRANSFER_REJECTION_CATEGORIES = [
    'Missing or Invalid Tax Declaration / Title',
    'Missing Deed of Sale / Donation',
    'Missing Vicinity Map',
    'Missing Certification of No Improvement',
    'Missing Tax Clearance',
    'Invalid or Missing Government ID',
];

const SA_NOTIFICATION_CATEGORIES = [
    'Missing Document',
    'Additional Requirements',
    'Request Status Update',
    'Land Transfer Status',
    'Completion / Approval',
    'Other Instruction',
    ...SA_DOCREQ_REJECTION_CATEGORIES,
    ...SA_LANDTRANSFER_REJECTION_CATEGORIES,
];

/** Whether a rejection reason belongs to the request's type (other categories always do). */
function sa_category_fits_flow(?string $category, string $flow): bool
{
    if ($category === null) {
        return true;
    }
    $isDocReason = in_array($category, SA_DOCREQ_REJECTION_CATEGORIES, true);
    $isLandReason = in_array($category, SA_LANDTRANSFER_REJECTION_CATEGORIES, true);
    if (!$isDocReason && !$isLandReason) {
        return true;
    }
    return $flow === 'docreq' ? $isDocReason : $isLandReason;
}

/** The SMS category staff picked, or null when none was sent. */
function sa_notification_category(array $data): ?string
{
    $value = trim((string) ($data['category'] ?? ''));
    if ($value === '') {
        return null;
    }
    if (!in_array($value, SA_NOTIFICATION_CATEGORIES, true)) {
        throw new SaHttpException(422);
    }
    return $value;
}

/** Human label for a request field, used in validation messages. */
function sa_field_label(string $key): string
{
    return [
        'topic' => 'Subject (used as the AI topic)',
        'details' => 'Context details',
        'title' => 'Subject',
        'body' => 'Message',
        'message' => 'Message',
        'image_url' => 'Image link',
        'scheduled_at' => 'Schedule date and time',
    ][$key] ?? ucfirst(str_replace('_', ' ', $key));
}

/** Trimmed text field. Limits count characters, matching the form's
 *  maxlength: “smart quotes”, ñ and — are 2-3 bytes each, so a byte limit
 *  rejected text the form itself allowed. A 65,535-byte ceiling (a MySQL
 *  TEXT column) still guards storage. */
function sa_text(array $data, string $key, int $max, bool $required = false): ?string
{
    $value = trim((string) ($data[$key] ?? ''));
    if ($required && $value === '') {
        throw new SaHttpException(422, 'Fill in the ' . sa_field_label($key) . '.');
    }
    if ($value === '') {
        return null;
    }
    if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
        throw new SaHttpException(422, sa_field_label($key) . ' contains characters that cannot be saved. Retype it and try again.');
    }
    if (mb_strlen($value, 'UTF-8') > $max || strlen($value) > 65535) {
        throw new SaHttpException(422, sa_field_label($key) . ' must be ' . number_format($max) . ' characters or fewer.');
    }
    return $value;
}

function sa_normalize_role(mixed $role): ?int
{
    $value = strtolower(trim((string) $role));
    return match ($value) {
        '2', 'staff', 'assessor', 'assessor staff' => 2,
        '3', 'admin', 'administrator' => 3,
        '4', 'head', 'department head', 'department_head', 'department-head', 'head of department' => 4,
        default => null,
    };
}

function sa_normalize_request_status(mixed $status): string
{
    $key = strtolower(trim(preg_replace('/\s+/', ' ', (string) $status) ?? ''));
    $statuses = [
        'received' => 'Received',
        'submitted' => 'Received',
        'pending' => 'Received',
        'processing' => 'Processing',
        'in progress' => 'Processing',
        'under review' => 'Processing',
        'in review' => 'Processing',
        'for review' => 'Processing',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'out for release' => 'Out for Release',
        'released' => 'Released',
        'ready for release' => 'Out for Release',
        'ready for pickup' => 'Out for Release',
        'for pickup' => 'Out for Release',
        'ready' => 'Out for Release',
        'for release' => 'Out for Release',
        'timed out' => 'Timed Out',
        'overdue' => 'Timed Out',
        'expired' => 'Timed Out',
    ];
    if (!isset($statuses[$key])) {
        throw new SaHttpException(422);
    }
    return $statuses[$key];
}

function sa_normalize_bridge_request(array $data): array
{
    $aliases = [
        'name' => ['fullName'],
        'role_id' => ['role'],
        'position_title' => ['position', 'positionTitle'],
        'contact_number' => ['contact'],
        'user_id' => ['id'],
        'announcement_id' => ['id'],
        'body' => ['content'],
        'audience' => ['postTo'],
        'message' => ['content'],
    ];
    foreach ($aliases as $target => $sources) {
        if (array_key_exists($target, $data)) {
            continue;
        }
        foreach ($sources as $source) {
            if (array_key_exists($source, $data)) {
                $data[$target] = $data[$source];
                break;
            }
        }
    }

    if (isset($data['role_id'])) {
        $roleId = sa_normalize_role($data['role_id']);
        if ($roleId === null) {
            throw new SaHttpException(422);
        }
        if (isset($data['audience'])) {
            $audience = strtolower(trim((string) $data['audience']));
            $data['audience'] = match ($audience) {
                'client', 'clients', 'client only', 'clients only' => 'client',
                'staff', 'staff only' => 'staff',
                'both', 'all', 'everyone', 'all users' => 'both',
                default => $data['audience'],
            };
        }
        $data['role_id'] = $roleId;
    }
    if (!isset($data['request_id']) && isset($data['requestRef'])) {
        $data['request_ref'] = trim((string) $data['requestRef']);
    }
    if (!isset($data['request_id']) &&
        in_array((string) ($data['action'] ?? ''), [
            'update_request_status',
            'send_notification',
            'start_processing',
            'complete_processing',
        ], true) &&
        isset($data['id'])) {
        $bridgeId = trim((string) $data['id']);
        if (ctype_digit($bridgeId)) {
            $data['request_id'] = (int) $bridgeId;
        } elseif (preg_match('/^(?:DR|LT)-\d{4}-[A-Z0-9]{1,12}(?:-[1-9])?$/i', $bridgeId)) {
            $data['request_ref'] = strtoupper($bridgeId);
        }
    }
    if (!isset($data['status']) && isset($data['requestStatus'])) {
        $data['status'] = $data['requestStatus'];
    }
    if (isset($data['status']) && in_array((string) ($data['action'] ?? ''), ['update_request_status'], true)) {
        $data['status'] = sa_normalize_request_status($data['status']);
    }
    if (!isset($data['scheduled_at']) && (isset($data['scheduleDate']) || isset($data['scheduleTime']))) {
        $date = trim((string) ($data['scheduleDate'] ?? ''));
        $time = trim((string) ($data['scheduleTime'] ?? ''));
        if ($date !== '' && $time !== '') {
            if (preg_match('/^\d{1,2}:\d{2}\s*[AP]M$/i', $time)) {
                $parsedTime = DateTimeImmutable::createFromFormat('!g:i A', strtoupper($time));
                if (!$parsedTime) {
                    throw new SaHttpException(422, 'Enter the schedule time like 9:05 PM.');
                }
                $time = $parsedTime->format('H:i:s');
            } elseif (strlen($time) === 5) {
                $time .= ':00';
            }
            $data['scheduled_at'] = $date . ' ' . $time;
        }
    }
    if (!isset($data['action'])) {
        return $data;
    }
    $actionMap = [
        'create_account' => 'admin_create_user',
        'edit_account' => 'admin_edit_user',
        'update_profile' => 'internal_update_profile',
        'save_announcement' => 'head_save_announcement',
        'archive_account' => 'admin_archive_user',
        'restore_account' => 'admin_restore_user',
        'delete_account' => 'admin_delete_user',
        'toggle_account' => 'admin_toggle_user',
        'delete_announcement' => 'head_delete_announcement',
        'announcement_transition' => 'head_announcement_transition',
    ];
    $data['action'] = $actionMap[(string) $data['action']] ?? $data['action'];
    if ($data['action'] === 'head_save_announcement') {
        $mode = strtolower(trim((string) ($data['publishMode'] ?? $data['publish_mode'] ?? 'draft')));
        $data['announcement_mode'] = match ($mode) {
            'publish', 'publish now', 'publish_now', 'publish immediately', 'now', 'published' => 'publish',
            'schedule', 'scheduled', 'schedule for later' => 'schedule',
            'draft', 'save draft', 'save' => 'draft',
            default => throw new SaHttpException(422, 'Choose Send, Schedule send, or Save Draft.'),
        };
        if ($data['announcement_mode'] === 'schedule' && !isset($data['scheduled_at'])) {
            throw new SaHttpException(422, 'Pick a date and time to schedule this announcement.');
        }
    }
    if ($data['action'] === 'head_announcement_transition') {
        $data['transition'] = match ((string) ($data['transition'] ?? '')) {
            'ann-publish-now' => 'publish',
            'ann-unpublish' => 'unpublish',
            'ann-cancel' => 'cancel',
            default => throw new SaHttpException(422),
        };
        $data['announcement_id'] = $data['announcement_id'] ?? $data['id'] ?? null;
    }
    if ($data['action'] === 'admin_toggle_user' && !isset($data['user_id'])) {
        $data['user_id'] = $data['id'] ?? null;
    }
    if ($data['action'] === 'head_delete_announcement' && !isset($data['announcement_id'])) {
        $data['announcement_id'] = $data['id'] ?? null;
    }
    if ($data['action'] === 'internal_update_profile' && !isset($data['new_password'])) {
        $data['new_password'] = $data['password'] ?? '';
    }
    return $data;
}

function sa_internal_or_fail(array $roles): array
{
    $user = sa_current_internal();
    if (!$user) {
        throw new SaHttpException(401, 'Your session has ended. Reload the page and sign in again.');
    }
    if (!in_array((string) $user['role'], $roles, true)) {
        throw new SaHttpException(403, 'Your account does not have permission to do this. If you switched accounts in another tab, reload this page.');
    }
    return $user;
}

function sa_client_or_fail(): array
{
    $client = sa_current_client();
    if (!$client) {
        throw new SaHttpException(401);
    }
    return $client;
}

function sa_actor_type(array $user): string
{
    return match ((int) $user['role_id']) {
        2 => 'staff',
        3 => 'admin',
        4 => 'head',
        default => throw new SaHttpException(403),
    };
}

function sa_audit(string $type, ?int $id, string $name, string $action, ?string $target = null): void
{
    $stmt = sa_db()->prepare(
        'INSERT INTO audit_log (actor_type, actor_id, actor_name, action, target)
         VALUES (:type, :id, :name, :action, :target)'
    );
    $stmt->execute(['type' => $type, 'id' => $id, 'name' => $name, 'action' => $action, 'target' => $target]);
}

function sa_user_session(string $type, int $id): int
{
    $stmt = sa_db()->prepare(
        'INSERT INTO user_sessions (user_type, user_id, ip_address, user_agent)
         VALUES (:type, :id, :ip, :agent)'
    );
    $stmt->execute([
        'type' => $type,
        'id' => $id,
        'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
        'agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ]);
    return (int) sa_db()->lastInsertId();
}

function sa_close_user_session(string $sessionKey): void
{
    $sessionId = filter_var($_SESSION[$sessionKey] ?? null, FILTER_VALIDATE_INT);
    if ($sessionId && $sessionId > 0) {
        $stmt = sa_db()->prepare('UPDATE user_sessions SET logout_at = NOW() WHERE id = :id AND logout_at IS NULL');
        $stmt->execute(['id' => $sessionId]);
    }
    unset($_SESSION[$sessionKey]);
}

function sa_login_client(array $data): array
{
    $email = strtolower((string) sa_text($data, 'email', 150, true));
    $password = (string) ($data['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 4096) {
        throw new SaHttpException(401);
    }
    $stmt = sa_db()->prepare(
        "SELECT id, first_name, last_name, email, contact_number, password_hash
         FROM clients WHERE email = :email AND status = 'Active' LIMIT 1"
    );
    $stmt->execute(['email' => $email]);
    $client = $stmt->fetch();
    if (!$client || !password_verify($password, $client['password_hash'])) {
        throw new SaHttpException(401);
    }

    sa_close_user_session('sa_client_session_id');
    sa_close_user_session('sa_internal_session_id');
    unset($_SESSION['sa_client_id'], $_SESSION['sa_internal_id']);
    session_regenerate_id(true);
    $_SESSION['sa_client_id'] = (int) $client['id'];
    $_SESSION['sa_client_session_id'] = sa_user_session('client', (int) $client['id']);
    $name = trim($client['first_name'] . ' ' . $client['last_name']);
    // The account ID identifies the client; the email address is not written to the audit log.
    sa_audit('client', (int) $client['id'], $name, 'Client login', 'Client account #' . (int) $client['id']);
    unset($client['password_hash']);
    return ['client' => $client, 'csrf' => sa_csrf_token()];
}

function sa_register_client(array $data): array
{
    $first = sa_text($data, 'first_name', 80, true);
    $last = sa_text($data, 'last_name', 80, true);
    $email = strtolower((string) sa_text($data, 'email', 150, true));
    $contact = sa_text($data, 'contact_number', 20);
    $password = (string) ($data['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10 || strlen($password) > 4096) {
        throw new SaHttpException(422);
    }
    $pdo = sa_db();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO clients (role_id, first_name, last_name, email, contact_number, password_hash, status)
             VALUES (1, :first, :last, :email, :contact, :hash, 'Active')"
        );
        $stmt->execute([
            'first' => $first,
            'last' => $last,
            'email' => $email,
            'contact' => $contact,
            'hash' => password_hash($password, PASSWORD_DEFAULT),
        ]);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            throw new SaHttpException(409);
        }
        throw $exception;
    }
    return sa_login_client(['email' => $email, 'password' => $password]);
}

/**
 * Validates one uploaded file for document $key, using the same rules as
 * DocumentRequirements and OCR: strictly smaller than 5 MB, and a real file
 * type allowed for that document (IDs and the authorization letter: JPG/PNG).
 */
function sa_validate_upload(array $file, string $key): array
{
    $allowedForKey = DocumentRequirements::allowedMimeTypes($key);
    if ($allowedForKey === []) {
        throw new SaHttpException(422, 'This document is not part of this request.');
    }
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        $message = match ($uploadError) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE =>
                'The uploaded file exceeds the server upload limit. Reduce its size or restart PHP with the configured upload limits.',
            UPLOAD_ERR_PARTIAL => 'The file upload was interrupted. Please try uploading it again.',
            UPLOAD_ERR_NO_FILE => 'Select a file for every required document.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION =>
                'The server could not receive the uploaded file. Please try again or contact support.',
            default => 'The uploaded file could not be received. Please try again.',
        };
        throw new SaHttpException(422, $message);
    }
    if (!is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
        throw new SaHttpException(422, 'The uploaded file could not be verified. Please select it again.');
    }
    $size = (int) ($file['size'] ?? 0);
    if (!DocumentRequirements::acceptsSize($size)) {
        throw new SaHttpException(422, 'Each uploaded file must be smaller than 5 MB.');
    }
    $original = basename(str_replace('\\', '/', (string) ($file['name'] ?? 'upload')));
    $original = preg_replace('/[\x00-\x1F\x7F]/u', '', $original) ?? 'upload';
    $original = substr($original, 0, 255);
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file((string) $file['tmp_name']);
    $allowed = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $identity = in_array($key, DocumentRequirements::IDENTITY_KEYS, true);
    if (!is_string($mime) || !isset($allowed[$mime]) || !in_array($mime, $allowedForKey, true)
        || $extension !== $allowed[$mime] && !($mime === 'image/jpeg' && $extension === 'jpeg')) {
        throw new SaHttpException(422, $identity
            ? 'Upload IDs and the authorization letter as a JPG or PNG image with a matching file extension.'
            : 'Upload a JPG, PNG, WEBP, or PDF file with a matching file extension.');
    }
    // Images the OCR step would refuse as too large (over 25 megapixels) are refused here
    // instead, so the applicant can fix the photo now rather than Staff finding later that
    // it "could not be read". Measured from the header only; a header without readable
    // dimensions is left for OCR to judge, as before. PDFs are not affected.
    if ($mime !== 'application/pdf') {
        $dimensions = @getimagesize((string) $file['tmp_name']);
        if (is_array($dimensions) && is_int($dimensions[0] ?? null) && is_int($dimensions[1] ?? null)
            && $dimensions[0] > 0 && $dimensions[1] > 0
            && $dimensions[0] * $dimensions[1] > OcrService::MAX_IMAGE_PIXELS) {
            throw new SaHttpException(422,
                'This photo\'s resolution is too high for automatic processing (over 25 megapixels). '
                . 'Please retake it at a lower resolution or crop it closer to the document, keeping the text sharp, and upload it again.');
        }
    }
    return [$original, $mime, $size, $allowed[$mime]];
}

/**
 * Throws when request $requestId is no longer in the database: the submission's
 * transaction was rolled back by the database (for example a deadlock while queueing the
 * AI check or the confirmation), so the submission must fail instead of returning a
 * reference that was never saved. Request IDs are never reused, so a missing ID cannot
 * be mistaken for another request.
 */
function sa_submission_still_saved(PDO $pdo, int $requestId, string $step): void
{
    $saved = $pdo->prepare('SELECT COUNT(*) FROM requests WHERE id = :id');
    $saved->execute(['id' => $requestId]);
    if ((int) $saved->fetchColumn() !== 1) {
        error_log('[SMART_ASSESS] A submission was rolled back by the database while ' . $step . '; the client was told it failed.');
        throw new RuntimeException('The submission transaction was rolled back while ' . $step . '.');
    }
}

/**
 * Commits a submission and says what happened: 'committed' (the request is saved), 'not_saved'
 * (it is not) or 'unknown'. A commit that throws (for example a dropped connection) has an
 * uncertain outcome: the database may have committed just before the connection was lost.
 * A fresh connection ($freshConnection, by default sa_db_connect()) then finds out, so a
 * saved request is never treated as failed (and its files deleted), and an unsaved one is
 * never reported as saved. 'unknown' means even that check failed: the caller keeps the files.
 */
/**
 * Commits a submission. If commit() itself fails (for example the connection dropped), the
 * outcome is uncertain: the server may still finish the commit a moment later. A fresh
 * connection then looks for the request several times ($retryDelays, in seconds before each
 * look). 'committed' when found; 'not_found' when every look missed it; 'unknown' when no
 * look could run. Only 'committed' counts as saved; the caller keeps every file otherwise.
 *
 * @param list<float|int> $retryDelays
 */
function sa_commit_submission(PDO $pdo, int $requestId, ?Closure $freshConnection = null, array $retryDelays = [0, 0.5, 1, 2]): string
{
    try {
        $pdo->commit();
        return 'committed';
    } catch (Throwable) {
        error_log('[SMART_ASSESS] The commit of a submission (request ID ' . $requestId . ') failed; checking on a new connection whether it was saved.');
    }
    $looked = false;
    foreach ($retryDelays as $delay) {
        if ($delay > 0) {
            usleep((int) round($delay * 1_000_000));
        }
        try {
            // A new connection for every look: the earlier one may be the next to drop.
            $fresh = $freshConnection !== null ? $freshConnection() : sa_db_connect();
            $stmt = $fresh->prepare('SELECT COUNT(*) FROM requests WHERE id = :id');
            $stmt->execute(['id' => $requestId]);
            $looked = true;
            if ((int) $stmt->fetchColumn() === 1) {
                return 'committed';
            }
        } catch (Throwable) {
            // no look this time; try again after the next delay
        }
    }
    if ($looked) {
        error_log('[SMART_ASSESS] Request ID ' . $requestId . ' was not found after its commit failed; its files are kept.');
        return 'not_found';
    }
    error_log('[SMART_ASSESS] Whether request ID ' . $requestId . ' was saved was not checked (no connection); its files are kept.');
    return 'unknown';
}

function sa_submit_request(array $data): array
{
    $flow = (string) ($data['flow'] ?? '');
    if (!in_array($flow, ['docreq', 'landtransfer'], true)) {
        throw new SaHttpException(422);
    }
    // The page sends one random key per application it submits and keeps it when a submission must be
    // retried (a lost response, a second click, a second press of Submit). A key this browser session
    // has already submitted returns that application's reference, so nothing is saved twice, even
    // without a saved draft. (PHP's session lock makes two such submissions run one after the other.)
    $submissionKey = sa_submission_key($data['submission_key'] ?? null);
    // Keys are remembered per application type: a key can only repeat the same kind of application.
    $earlier = $submissionKey !== null ? sa_session_submission($flow . ':' . $submissionKey) : null;
    if ($earlier !== null) {
        return ['reference_no' => $earlier, 'status' => 'Received', 'duplicate' => true];
    }
    $fields = [
        'first_name' => [80, true],
        'middle_name' => [80, false],
        'last_name' => [80, true],
        'contact_number' => [20, true],
        'email' => [150, false],
        'address_line' => [255, true],
        'province' => [80, false],
        'city' => [80, false],
        'zip_code' => [10, true],
        'purpose' => [80, false],
        'arp_number' => [60, true],
        'property_address' => [255, false],
        'barangay' => [100, true],
        'requester_barangay' => [100, false],
    ];
    $values = [];
    foreach ($fields as $key => [$limit, $required]) {
        $values[$key] = sa_text($data, $key, $limit, $required);
    }
    $values['province'] = $values['province'] ?? 'Batangas';
    $values['city'] = $values['city'] ?? 'Mabini';
    $values['purpose'] ??= $flow === 'landtransfer' ? 'Land Transfer' : null;
    $values['property_address'] ??= 'Barangay ' . $values['barangay'] . ' - ARP ' . $values['arp_number'];
    // The requester may file for another owner, so their own barangay is kept
    // with their address; `barangay` stays the PROPERTY's barangay.
    if (!empty($values['requester_barangay']) &&
        stripos((string) $values['address_line'], (string) $values['requester_barangay']) === false) {
        $values['address_line'] = mb_substr($values['address_line'] . ', Barangay ' . $values['requester_barangay'], 0, 255);
    }
    // Document Requests: one application may ask for several different documents (up to
    // DocumentRequirements::MAX_DOCUMENTS_PER_APPLICATION), each with its own purpose. Without
    // a list, the single document_type and purpose fields are used, as before.
    $items = null;
    if ($flow === 'docreq' && array_key_exists('document_requests', $data)) {
        $items = sa_document_request_items($data['document_requests']);
        $values['purpose'] = $items[0]['purpose'];
    } elseif ($flow === 'docreq') {
        // One document sent the earlier way (document_type and purpose): the same lists apply.
        $items = [[
            'document_type' => sa_document_request_choice($data['document_type'] ?? null, 'type'),
            'purpose' => sa_document_request_choice($data['purpose'] ?? null, 'purpose'),
        ]];
        $values['purpose'] = $items[0]['purpose'];
    }
    if ($values['purpose'] === null) {
        throw new SaHttpException(422);
    }
    // Email is optional; when one is given it must be a valid address.
    if ($values['email'] !== null && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        throw new SaHttpException(422, 'Enter a valid email address.');
    }
    // Store a missing email as NULL; until the 20261015 migration makes the
    // column nullable, fall back to an empty string so submission still works.
    if ($values['email'] === null && !sa_column_nullable('requests', 'email')) {
        $values['email'] = '';
    }
    if (!preg_match('/^\+63\d{10}$/', (string) $values['contact_number'])) {
        throw new SaHttpException(422, 'Enter 10 digits after the +63 contact prefix.');
    }
    if (!preg_match('/^\d{4}$/', (string) $values['zip_code'])) {
        throw new SaHttpException(422, 'Enter a four-digit ZIP code.');
    }
    if (!preg_match('/^14-\d{4}-\d{5}$/', (string) $values['arp_number'])) {
        throw new SaHttpException(422, 'Enter the ARP number in 14-XXXX-XXXXX format.');
    }
    $values['document_type'] = $flow === 'docreq' ? ($items[0]['document_type'] ?? sa_text($data, 'document_type', 120, true)) : null;
    $items ??= [['document_type' => $values['document_type'], 'purpose' => $values['purpose']]];
    $isApplication = count($items) > 1;
    if ($isApplication && !sa_applications_available()) {
        throw new SaHttpException(422, 'Several documents in one application are not available yet. Submit one document per application.');
    }
    $values['transfer_type'] = $flow === 'landtransfer' ? sa_text($data, 'transfer_type', 40, true) : null;
    $values['is_owner'] = filter_var($data['is_owner'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    $client = sa_current_client();
    $files = [];
    foreach ($_FILES as $field => $file) {
        if (!str_starts_with((string) $field, 'file_')) {
            continue;
        }
        $key = substr((string) $field, 5);
        if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $key) || !is_array($file)) {
            throw new SaHttpException(422);
        }
        $files[$key] = $file;
    }
    // Only the National ID is accepted (DocumentRequirements::ACCEPTED_ID_TYPE), front and back, for every
    // ID; the applicant no longer chooses a type. An ID type sent by a page opened before this rule
    // (owner_id_type / requester_id_type) is ignored and not stored.
    // The required documents and their labels come only from the server
    // (DocumentRequirements). A "documents" list sent by the browser is ignored,
    // so it can neither drop a requirement nor add or relabel a document.
    $documents = DocumentRequirements::requirementsFor($flow, (bool) $values['is_owner'], true);
    foreach (array_keys($files) as $key) {
        if (!isset($documents[$key])) {
            throw new SaHttpException(422, 'One of the uploaded files is not a document this request needs. Remove it and try again.');
        }
    }
    $preparedFiles = [];
    foreach ($files as $key => $file) {
        $preparedFiles[$key] = sa_validate_upload($file, $key);
    }

    $pdo = sa_db();
    $storedFiles = [];
    $draftOriginals = [];   // draft files copied into this request: removed only after the commit is confirmed
    $keepFiles = false;   // set when a commit's outcome is unknown: then no file is removed
    $requestId = 0;
    $unusedDraftFiles = [];
    $draftCode = isset($data['draft_token']) && sa_drafts_enabled() ? sa_draft_normalize_code($data['draft_token']) : null;
    try {
        $pdo->beginTransaction();
        // A submission that comes from a saved draft locks that draft. If it
        // was already submitted (double click, retry after a lost response,
        // second tab), return the existing reference instead of a duplicate.
        $draft = null;
        $draftFiles = [];
        if ($draftCode !== null) {
            $lock = $pdo->prepare('SELECT * FROM request_drafts WHERE token_hash = :h LIMIT 1 FOR UPDATE');
            $lock->execute(['h' => sa_draft_hash($draftCode)]);
            $draft = $lock->fetch() ?: null;
            if ($draft !== null && $draft['submitted_reference'] !== null) {
                $pdo->commit();
                return ['reference_no' => (string) $draft['submitted_reference'], 'status' => 'Received', 'duplicate' => true];
            }
            if ($draft !== null && $draft['flow'] === $flow) {
                $rows = $pdo->prepare('SELECT doc_key, original_name, stored_path, mime_type, file_size FROM request_draft_files WHERE draft_id = :id');
                $rows->execute(['id' => $draft['id']]);
                foreach ($rows->fetchAll() as $row) {
                    $path = sa_draft_file_path((string) $row['stored_path']);
                    if ($path !== null && is_file($path)) {
                        $draftFiles[(string) $row['doc_key']] = $row + ['path' => $path];
                    }
                }
                // A saved draft file counts only for a document this request needs,
                // and must meet the same type and size rules as a new upload.
                foreach ($draftFiles as $key => $draftFile) {
                    if (!isset($documents[$key])) {
                        $unusedDraftFiles[] = (string) $draftFile['path'];
                        unset($draftFiles[$key]);
                        continue;
                    }
                    $realMime = (new finfo(FILEINFO_MIME_TYPE))->file((string) $draftFile['path']);
                    if (!in_array($realMime, DocumentRequirements::allowedMimeTypes($key), true)
                        || !DocumentRequirements::acceptsSize((int) filesize((string) $draftFile['path']))) {
                        throw new SaHttpException(422, 'Upload "' . $documents[$key] . '" again: saved files must be smaller than 5 MB, and IDs and the authorization letter must be JPG or PNG images.');
                    }
                }
            }
        }
        // Several documents in one application: every required file must be present, newly uploaded
        // or saved with the draft, or nothing at all is saved (this runs before anything is written).
        // A single document keeps the earlier rule: a missing file is recorded for Staff to follow up.
        if ($isApplication) {
            $missingLabels = [];
            foreach ($documents as $key => $label) {
                if (!isset($files[$key]) && !isset($draftFiles[$key])) {
                    $missingLabels[] = $label;
                }
            }
            if ($missingLabels !== []) {
                throw new SaHttpException(422, 'Upload every required document before submitting: ' . implode(', ', $missingLabels) . '. Nothing was submitted.'
                    . ' If you do not see a place to upload one of these, please reload this page and try again.');
            }
        }
        // Every National ID needs its front AND back photo, newly uploaded or saved with the draft, for one
        // document or several. Checked here, whatever the page did, before anything is saved.
        $missingSides = [];
        foreach (DocumentRequirements::ID_BACK_KEYS as $front => $back) {
            foreach ([$front, $back] as $side) {
                if (isset($documents[$side]) && !isset($files[$side]) && !isset($draftFiles[$side])) {
                    $missingSides[] = $documents[$side];
                }
            }
        }
        if ($missingSides !== []) {
            throw new SaHttpException(422, 'Please upload clear photos of both the front and the back of your National ID: ' . implode(', ', $missingSides)
                . ' is missing. Nothing was submitted. If you do not see a place to upload it, please reload this page and try again.');
        }
        // Server-side Terms and Conditions check (not just the checkbox).
        $termsAcceptanceId = sa_terms_require($pdo, $data, $flow);
        // A multi-item Document Request uses an APP parent reference. Each
        // child remains its own request with an independent DR reference.
        $reference = $isApplication ? sa_new_application_reference($pdo) : sa_new_reference($pdo, $flow);
        $applicationId = null;
        if ($isApplication) {
            $pdo->prepare('INSERT INTO request_applications (reference_no, flow, client_id, item_count) VALUES (:ref, :flow, :client, :count)')
                ->execute(['ref' => $reference, 'flow' => $flow, 'client' => $client['id'] ?? null, 'count' => count($items)]);
            $applicationId = (int) $pdo->lastInsertId();
        }
        $stmt = $pdo->prepare(
            "INSERT INTO requests
             (client_id, reference_no, flow, first_name, middle_name, last_name, contact_number, email,
              address_line, province, city, zip_code, document_type, transfer_type, purpose, arp_number,
              property_address, barangay, is_owner, status, requirement_complete" . ($isApplication ? ', application_id, item_no' : '') . ")
             VALUES
             (:client_id, :reference_no, :flow, :first_name, :middle_name, :last_name, :contact_number, :email,
              :address_line, :province, :city, :zip_code, :document_type, :transfer_type, :purpose, :arp_number,
              :property_address, :barangay, :is_owner, 'Received', 0" . ($isApplication ? ', :application_id, :item_no' : '') . ")"
        );
        $privateBase = dirname(__DIR__) . '/private_uploads';
        $uploadDir = $privateBase . '/requests';
        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0750, true) && !is_dir($uploadDir)) {
            throw new RuntimeException('Unable to create upload directory.');
        }
        $realUploadDir = realpath($uploadDir);
        $realBase = realpath($privateBase);
        if ($realUploadDir === false || $realBase === false || !str_starts_with($realUploadDir . DIRECTORY_SEPARATOR, $realBase . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Upload directory is outside the configured location.');
        }

        // request_documents.id_type_hint (migration 20261121) keeps the ID types applicants chose before the
        // National-ID-only rule; new submissions leave it empty (the label says which rule applies).
        $documentInsert = $pdo->prepare(
            'INSERT INTO request_documents (request_id, doc_key, label, original_name, stored_path, mime_type, file_size, file_status)
             VALUES (:request_id, :doc_key, :label, :original_name, :stored_path, :mime_type, :file_size, :file_status)'
        );
        $insertDocument = static function (array $row) use ($documentInsert): void {
            $documentInsert->execute($row);
        };
        $validationInsert = $pdo->prepare(
            "INSERT INTO document_validation (request_document_id, validation_status)
             VALUES (:document_id, 'pending')"
        );
        $requestIds = [];
        $requestReferences = [];
        // The uploaded files are shared by every document of the application: stored once for the
        // first document, then copied, so each document request keeps its own files for Staff.
        $sharedFiles = [];
        foreach ($items as $index => $item) {
            $itemReference = $isApplication ? sa_new_reference($pdo, 'docreq') : $reference;
            $requestReferences[] = $itemReference;
            $stmt->execute([
                'client_id' => $client['id'] ?? null,
                'reference_no' => $itemReference,
                'flow' => $flow,
                'first_name' => $values['first_name'],
                'middle_name' => $values['middle_name'],
                'last_name' => $values['last_name'],
                'contact_number' => $values['contact_number'],
                'email' => $values['email'],
                'address_line' => $values['address_line'],
                'province' => $values['province'],
                'city' => $values['city'],
                'zip_code' => $values['zip_code'],
                'document_type' => $item['document_type'],
                'transfer_type' => $values['transfer_type'],
                'purpose' => $item['purpose'],
                'arp_number' => $values['arp_number'],
                'property_address' => $values['property_address'],
                'barangay' => $values['barangay'],
                'is_owner' => $values['is_owner'],
            ] + ($isApplication ? ['application_id' => $applicationId, 'item_no' => $index + 1] : []));
            $itemId = (int) $pdo->lastInsertId();
            $requestIds[] = $itemId;
            if ($index === 0) {
                $requestId = $itemId;
            }
            $missing = 0;
            foreach ($documents as $key => $label) {
                if ($index > 0) {
                    if (isset($sharedFiles[$key])) {
                        $shared = $sharedFiles[$key];
                        $storedName = $itemId . '_' . bin2hex(random_bytes(16)) . '.' . $shared['extension'];
                        $destination = $realUploadDir . DIRECTORY_SEPARATOR . $storedName;
                        if (!@copy($shared['path'], $destination) || filesize($destination) !== filesize($shared['path'])) {
                            @unlink($destination);
                            throw new RuntimeException('Unable to store a copy of an uploaded file.');
                        }
                        chmod($destination, 0640);
                        $storedFiles[] = $destination;
                        $insertDocument([
                            'request_id' => $itemId,
                            'doc_key' => $key,
                            'label' => $label,
                            'original_name' => $shared['original'],
                            'stored_path' => 'private_uploads/requests/' . $storedName,
                            'mime_type' => $shared['mime'],
                            'file_size' => $shared['size'],
                            'file_status' => 'ok',
                        ]);
                    } else {
                        $missing++;
                        $insertDocument([
                            'request_id' => $itemId, 'doc_key' => $key, 'label' => $label, 'original_name' => null,
                            'stored_path' => null, 'mime_type' => null, 'file_size' => null, 'file_status' => 'missing',
                        ]);
                    }
                } elseif (isset($files[$key])) {
                    [$original, $mime, $size, $extension] = $preparedFiles[$key];
                    $storedName = $itemId . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
                    $destination = $realUploadDir . DIRECTORY_SEPARATOR . $storedName;
                    if (!move_uploaded_file((string) $files[$key]['tmp_name'], $destination)) {
                        throw new RuntimeException('Unable to store uploaded file.');
                    }
                    chmod($destination, 0640);
                    $storedFiles[] = $destination;
                    $sharedFiles[$key] = ['path' => $destination, 'original' => $original, 'mime' => $mime, 'size' => $size, 'extension' => $extension];
                    $insertDocument([
                        'request_id' => $itemId,
                        'doc_key' => $key,
                        'label' => $label,
                        'original_name' => $original,
                        'stored_path' => 'private_uploads/requests/' . $storedName,
                        'mime_type' => $mime,
                        'file_size' => $size,
                        'file_status' => 'ok',
                    ]);
                } elseif (isset($draftFiles[$key])) {
                    // Saved with the draft earlier: COPIED into the request folder, not renamed. A new file
                    // gets the folder's default access entries (the AI dispatcher's read group, when that
                    // is installed), and the draft keeps its own file until this request is committed, so
                    // a failed or uncertain submission never takes the draft's documents away.
                    $draftFile = $draftFiles[$key];
                    $extension = strtolower(pathinfo((string) $draftFile['path'], PATHINFO_EXTENSION));
                    $storedName = $itemId . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
                    $destination = $realUploadDir . DIRECTORY_SEPARATOR . $storedName;
                    if (!@copy((string) $draftFile['path'], $destination) || filesize($destination) !== filesize((string) $draftFile['path'])) {
                        @unlink($destination);
                        throw new RuntimeException('Unable to store a saved draft file.');
                    }
                    chmod($destination, 0640);
                    $storedFiles[] = $destination;   // the copy: removed if the submission is not saved
                    $draftOriginals[] = (string) $draftFile['path'];
                    $sharedFiles[$key] = ['path' => $destination, 'original' => $draftFile['original_name'], 'mime' => $draftFile['mime_type'],
                        'size' => (int) $draftFile['file_size'], 'extension' => $extension];
                    $insertDocument([
                        'request_id' => $itemId,
                        'doc_key' => $key,
                        'label' => $label,
                        'original_name' => $draftFile['original_name'],
                        'stored_path' => 'private_uploads/requests/' . $storedName,
                        'mime_type' => $draftFile['mime_type'],
                        'file_size' => (int) $draftFile['file_size'],
                        'file_status' => 'ok',
                    ]);
                } else {
                    $missing++;
                    $insertDocument([
                        'request_id' => $itemId,
                        'doc_key' => $key,
                        'label' => $label,
                        'original_name' => null,
                        'stored_path' => null,
                        'mime_type' => null,
                        'file_size' => null,
                        'file_status' => 'missing',
                    ]);
                }
                $validationInsert->execute(['document_id' => (int) $pdo->lastInsertId()]);
            }
            if (count($documents) > 0 && $missing === 0) {
                $pdo->prepare('UPDATE requests SET requirement_complete = 1 WHERE id = :id')->execute(['id' => $itemId]);
            }
            $pdo->prepare(
                "INSERT INTO request_status_log (request_id, status, actor, sms_body)
                 VALUES (:id, 'Received', 'client', :body)"
            )->execute([
                'id' => $itemId,
                'body' => $isApplication
                    ? 'Your application ' . $reference . ' has been received (document ' . ($index + 1) . ' of ' . count($items) . ': ' . $item['document_type'] . ').'
                    : 'Your request ' . $reference . ' has been received.',
            ]);
        }
        if ($client) {
            $notification = $pdo->prepare(
                "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status)
                 VALUES (:client_id, :request_id, 'request_received', :message, 'system', 'sent')"
            );
            $notification->execute([
                'client_id' => $client['id'],
                'request_id' => $requestId,
                'message' => $isApplication
                    ? 'Your application ' . $reference . ' with ' . count($items) . ' document requests has been received.'
                    : 'Your request ' . $reference . ' has been received.',
            ]);
        }
        sa_terms_link($pdo, $termsAcceptanceId, $requestId);
        if ($draft !== null) {
            // The draft becomes a receipt of this submission: personal data and
            // files are removed; the row is kept for a day to catch duplicates.
            $pdo->prepare(
                "UPDATE request_drafts SET submitted_request_id = :rid, submitted_reference = :ref, submitted_at = NOW(),
                        form_data = '{}', expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = :id"
            )->execute(['rid' => $requestId, 'ref' => $reference, 'id' => $draft['id']]);
            $pdo->prepare('DELETE FROM request_draft_files WHERE draft_id = :id')->execute(['id' => $draft['id']]);
        }
        // AI document check: queued with the request and processed later by the
        // private AI worker, so the client never waits for it. Only when the
        // Privacy Policy that describes it is in effect for this submission
        // (SMART_ASSESS_AI_PRIVACY_EFFECTIVE_AT); otherwise nothing is queued.
        // If queueing fails, the submission still succeeds: the queue insert runs behind
        // a savepoint, so a failed insert is undone without touching the request.
        if (AiVerification::available($pdo)) {
            $queueing = $requestId;   // the document request being queued, for the log below
            try {
                $pdo->exec('SAVEPOINT sa_ai_queue');
                foreach ($requestIds as $queuedId) {
                    $queueing = $queuedId;
                    AiVerification::enqueueIfEligible($pdo, $queuedId);
                }
            } catch (Throwable) {
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT sa_ai_queue');
                } catch (Throwable) {
                    // No savepoint: either it was never made, or the database rolled the whole
                    // transaction back (a deadlock). Then the request itself is gone, and the
                    // submission must fail instead of returning a reference that was never saved.
                    sa_submission_still_saved($pdo, $requestId, 'queueing the AI check');
                }
                // One savepoint covers every document of the application, so a failure leaves none of them
                // queued (Staff can run each check from Document Review); the log names the one that failed.
                error_log('[SMART_ASSESS_AI] Could not queue the AI check for request ID ' . $queueing
                    . ($isApplication ? ' (application ' . $reference . ', ' . count($requestIds) . ' documents; none of them were queued)' : '') . '.');
            }
        }
        // Automatic confirmation (SMS, and email when given): queued with the request,
        // sent after the response. If queueing fails, the submission still succeeds.
        $confirmations = 0;
        try {
            $pdo->exec('SAVEPOINT sa_confirmation');
            $confirmations = sa_confirmation_queue($pdo, $requestId, isset($client['id']) ? (int) $client['id'] : null,
                $reference, (string) $values['contact_number'], $values['email'] !== null ? (string) $values['email'] : null);
        } catch (Throwable) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT sa_confirmation');
            } catch (Throwable) {
                // No savepoint: it was never made (nothing was queued), or the database rolled the
                // whole transaction back (a deadlock), taking the request with it. Then the
                // submission fails here instead of returning a reference that was never saved.
                sa_submission_still_saved($pdo, $requestId, 'queueing the confirmation');
            }
            $confirmations = 0;
            error_log('[SMART_ASSESS_CONFIRM] Could not queue the confirmation for request ID ' . $requestId . '; the request was saved.');
        }
        $committed = sa_commit_submission($pdo, $requestId);
        if ($committed !== 'committed') {
            // The commit's outcome is uncertain (not found after several looks, or no look possible):
            // keep every file, the request's copies and the draft's own, because the request may still
            // turn out saved and must never lose its documents. The client is told it failed and can
            // check tracking; an orphaned copy costs only disk space.
            $keepFiles = true;
            throw new RuntimeException('The submission could not be confirmed as saved (commit ' . $committed . ').');
        }
        // Last check before success is reported: the request really is saved. A transaction the
        // database dropped earlier (a deadlock) would otherwise "commit" nothing silently.
        // Only a confirmed "not found" fails it: if this check itself cannot run (a dropped
        // connection), the commit above did succeed, so the saved request and its files are kept.
        try {
            sa_submission_still_saved($pdo, $requestId, 'saving the submission');
        } catch (PDOException) {
            error_log('[SMART_ASSESS] Could not re-check a committed submission (request ID ' . $requestId . '); it was committed.');
        }
        // Committed: the draft's own copies of the files it handed over, and saved draft files for
        // documents this request does not need, are no longer kept.
        foreach (array_merge($draftOriginals, $unusedDraftFiles) as $path) {
            if (is_file($path) && !@unlink($path)) {
                error_log('[SMART_ASSESS] Could not remove a draft file after request ID ' . $requestId . ' was saved.');
            }
        }

        // The only automatic messages: the confirmation of this submission. Status
        // changes never send one; staff send everything else from the Notifications page.
        if ($confirmations > 0) {
            sa_confirmation_kick($requestId);
        }

        // This browser session submitted it, so its receipt and tracking show the
        // full applicant name (the duplicate return above records nothing).
        sa_remember_submitted_reference($reference);
        if ($submissionKey !== null) {
            sa_remember_submission($flow . ':' . $submissionKey, $reference);
        }
        return ['reference_no' => $reference, 'status' => 'Received']
            + ($isApplication ? ['documents' => array_map(static fn (int $i): array => ['reference_no' => $requestReferences[$i],
                'document_type' => $items[$i]['document_type']], array_keys($items))] : []);
    } catch (Throwable $exception) {
        // A lost connection makes rollBack() itself fail; the database then discards the
        // uncommitted transaction on its own. Either way the clean-up below must still run.
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable) {
            error_log('[SMART_ASSESS] Rolling back a failed submission failed (the connection was probably lost); the database discards it.');
        }
        if ($keepFiles) {
            error_log('[SMART_ASSESS] Kept the uploaded files of request ID ' . $requestId . ': it is not known whether it was saved.');
            throw $exception;
        }
        // Definitely not saved (the failure came before the commit): remove this request's copies and
        // uploads. The draft's own files were never touched, so the draft is unchanged.
        foreach ($storedFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        throw $exception;
    }
}

/**
 * The document requests of one application: 1 to DocumentRequirements::MAX_DOCUMENTS_PER_APPLICATION
 * items, each a document type and its purpose; the same document type cannot be chosen twice.
 *
 * @return list<array{document_type: string, purpose: string}>
 */
function sa_document_request_items(mixed $raw): array
{
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
        throw new SaHttpException(422, 'Choose at least one document to request.');
    }
    if (count($raw) > DocumentRequirements::MAX_DOCUMENTS_PER_APPLICATION) {
        throw new SaHttpException(422, 'One application can include up to ' . DocumentRequirements::MAX_DOCUMENTS_PER_APPLICATION . ' documents.');
    }
    // Each document request is checked on its own, and a refusal names which one ("Document Request 2:
    // ..."), as the page numbers them. Only the listed documents and purposes are accepted
    // (DocumentRequirements), saved with their listed spelling.
    $items = [];
    $seen = [];
    $several = count($raw) > 1;
    foreach ($raw as $index => $item) {
        $which = $several ? 'Document Request ' . ($index + 1) . ': ' : '';
        if (!is_array($item)) {
            throw new SaHttpException(422, $which . 'Choose a document type and a purpose.');
        }
        $type = sa_document_request_choice($item['document_type'] ?? null, 'type', $which);
        $purpose = sa_document_request_choice($item['purpose'] ?? null, 'purpose', $which);
        if (isset($seen[$type])) {
            throw new SaHttpException(422, $which . 'Each document can be chosen only once in an application. Remove the repeated "' . $type . '".');
        }
        $seen[$type] = true;
        $items[] = ['document_type' => $type, 'purpose' => $purpose];
    }
    return $items;
}

/** A Document Request's document type or purpose, as listed (DocumentRequirements), or a 422 that says which. */
function sa_document_request_choice(mixed $value, string $what, string $which = ''): string
{
    $empty = !is_string($value) || trim($value) === '';
    $listed = $what === 'type' ? DocumentRequirements::documentRequestType($value) : DocumentRequirements::documentRequestPurpose($value);
    if ($listed !== null) {
        return $listed;
    }
    $name = $what === 'type' ? 'document type' : 'purpose';
    throw new SaHttpException(422, $which . ($empty ? 'Select a ' . $name . '.' : 'Select a ' . $name . ' from the list.')
        . ($empty ? '' : ' If the list on your page looks different, reload the page and try again.'));
}

function sa_update_request_status(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $id = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id && isset($data['request_ref'])) {
        $lookup = sa_db()->prepare('SELECT id FROM requests WHERE reference_no = :ref');
        $lookup->execute(['ref' => strtoupper((string) $data['request_ref'])]);
        $id = filter_var($lookup->fetchColumn(), FILTER_VALIDATE_INT);
    }
    $status = (string) ($data['status'] ?? '');
    $validStatuses = ['Received', 'Processing', 'Approved', 'Rejected', 'Out for Release', 'Released', 'Timed Out'];
    if (!$id || !in_array($status, $validStatuses, true)) {
        throw new SaHttpException(422);
    }
    if ($status === 'Processing') {
        return sa_start_request_processing(['request_id' => $id]);
    }
    if ($status === 'Released') {
        return sa_release_request(['request_id' => $id]);
    }
    if (in_array($status, ['Approved', 'Rejected', 'Out for Release'], true)) {
        return sa_complete_request_processing(['request_id' => $id], $status);
    }
    $advisory = sa_text($data, 'advisory', 2000);
    $pdo = sa_db();
    sa_require_request_row_locks($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, client_id, reference_no, contact_number, status, processing_started_at, processing_staff_id
             FROM requests WHERE id = :id FOR UPDATE'
        );
        $stmt->execute(['id' => $id]);
        $request = $stmt->fetch();
        if (!$request) {
            throw new SaHttpException(404);
        }
        if ($request['processing_staff_id'] !== null &&
            (int) $request['processing_staff_id'] !== (int) $user['id']) {
            throw new SaHttpException(409, 'This request is assigned to another staff member.');
        }
        if ($status === 'Received' && $request['processing_started_at'] !== null) {
            throw new SaHttpException(409, 'A request cannot return to Pending after processing has started.');
        }
        $pdo->prepare('UPDATE requests SET status = :status, advisory = :advisory WHERE id = :id')
            ->execute(['status' => $status, 'advisory' => $advisory, 'id' => $id]);
        $body = 'The status of request ' . $request['reference_no'] . ' is now ' . $status . '.';
        $pdo->prepare(
            "INSERT INTO request_status_log (request_id, status, actor, sms_body)
             VALUES (:id, :status, 'staff', :body)"
        )->execute(['id' => $id, 'status' => $status, 'body' => $body]);
        if ($request['client_id'] !== null) {
            $pdo->prepare(
                "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status)
                 VALUES (:client_id, :request_id, 'status_update', :message, 'system', 'sent')"
            )->execute(['client_id' => $request['client_id'], 'request_id' => $id, 'message' => $body]);
        }
        $pdo->prepare('INSERT INTO activity_logs (user_id, action, request_id) VALUES (:user, :action, :request)')
            ->execute(['user' => $user['id'], 'action' => 'Updated status to ' . $status, 'request' => $id]);
        sa_audit('staff', (int) $user['id'], (string) $user['name'], 'Request status changed', $request['reference_no']);
        $pdo->commit();
        // Status changes appear in request tracking only; no SMS or email.
        return ['request_id' => (int) $id, 'status' => $status];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/** Record that the applicant collected one child request. */
function sa_release_request(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $id = sa_processing_request_id($data); $pdo = sa_db(); sa_require_request_row_locks($pdo); $pdo->beginTransaction();
    try {
        $stmt=$pdo->prepare('SELECT id,client_id,reference_no,status,processing_staff_id FROM requests WHERE id=:id FOR UPDATE');
        $stmt->execute(['id'=>$id]); $r=$stmt->fetch();
        if (!$r) throw new SaHttpException(404);
        if ($r['status'] !== 'Out for Release') throw new SaHttpException(409,'Only a request marked Out for Release can be recorded as Released.');
        if ($r['processing_staff_id'] !== null && (int)$r['processing_staff_id'] !== (int)$user['id']) throw new SaHttpException(409,'Only the assigned staff member can release this request.');
        $pdo->prepare("UPDATE requests SET status='Released' WHERE id=:id")->execute(['id'=>$id]);
        $message='Request '.$r['reference_no'].' was released to the applicant.';
        $pdo->prepare("INSERT INTO request_status_log (request_id,status,actor,sms_body) VALUES (:id,'Released','staff',:body)")->execute(['id'=>$id,'body'=>$message]);
        if ($r['client_id'] !== null) $pdo->prepare("INSERT INTO notifications (client_id,request_id,type,message,channel,delivery_status) VALUES (:c,:r,'status_update',:m,'system','sent')")
            ->execute(['c'=>$r['client_id'],'r'=>$id,'m'=>$message]);
        sa_audit('staff',(int)$user['id'],(string)$user['name'],'Request released to applicant',(string)$r['reference_no']);
        $pdo->commit(); return ['request_id'=>$id,'status'=>'Released'];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function sa_processing_request_id(array $data): int
{
    $id = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id && isset($data['request_ref'])) {
        $lookup = sa_db()->prepare('SELECT id FROM requests WHERE reference_no = :ref');
        $lookup->execute(['ref' => strtoupper((string) $data['request_ref'])]);
        $id = filter_var($lookup->fetchColumn(), FILTER_VALIDATE_INT);
    }
    if (!$id || $id < 1) {
        throw new SaHttpException(422);
    }
    return (int) $id;
}

function sa_require_request_row_locks(PDO $pdo): void
{
    $engine = $pdo->query(
        "SELECT ENGINE FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'requests'"
    )->fetchColumn();
    if (strtoupper((string) $engine) !== 'INNODB') {
        throw new SaHttpException(
            503,
            'Request processing requires the requests table to use the InnoDB storage engine.'
        );
    }
}

function sa_start_request_processing(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $id = sa_processing_request_id($data);
    $pdo = sa_db();
    sa_require_request_row_locks($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, client_id, reference_no, contact_number, status, processing_started_at,
                    processing_completed_at, processing_duration_seconds,
                    processing_staff_id, processing_staff_name
             FROM requests WHERE id = :id FOR UPDATE'
        );
        $stmt->execute(['id' => $id]);
        $request = $stmt->fetch();
        if (!$request) {
            throw new SaHttpException(404);
        }
        if (in_array($request['status'], ['Approved', 'Rejected', 'Out for Release', 'Released', 'Timed Out'], true)) {
            throw new SaHttpException(409, 'Processing cannot be started for a closed request.');
        }
        if ($request['processing_staff_id'] !== null &&
            (int) $request['processing_staff_id'] !== (int) $user['id']) {
            throw new SaHttpException(409, 'This request has already been accepted by another staff member.');
        }
        $isNewAssignment = $request['processing_staff_id'] === null;
        $isNewStart = $request['processing_started_at'] === null;
        if ($isNewAssignment || $isNewStart) {
            $pdo->prepare(
                "UPDATE requests
                 SET processing_staff_id = COALESCE(processing_staff_id, :staff_id),
                     processing_staff_name = COALESCE(processing_staff_name, :staff_name),
                     status = 'Processing',
                     processing_started_at = COALESCE(processing_started_at, CURRENT_TIMESTAMP)
                 WHERE id = :id"
            )->execute([
                'staff_id' => $user['id'],
                'staff_name' => $user['name'],
                'id' => $id,
            ]);
            $request['status'] = 'Processing';
            $request['processing_staff_id'] = (int) $user['id'];
            $request['processing_staff_name'] = (string) $user['name'];
            $startedAtQuery = $pdo->prepare('SELECT processing_started_at FROM requests WHERE id = :id');
            $startedAtQuery->execute(['id' => $id]);
            $startedAt = (string) $startedAtQuery->fetchColumn();
            $event = sprintf(
                'Accepted and started processing by %s (staff ID: %d) at %s.',
                (string) $user['name'],
                (int) $user['id'],
                $startedAt
            );
            $pdo->prepare(
                "INSERT INTO request_status_log (request_id, status, actor, sms_body)
                 VALUES (:id, 'Processing', 'staff', :message)"
            )->execute(['id' => $id, 'message' => $event]);
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, actor_name, action, request_id)
                 VALUES (:user, :actor_name, :action, :request)'
            )
                ->execute([
                    'user' => $user['id'],
                    'actor_name' => $user['name'],
                    'action' => 'Accepted request and started processing',
                    'request' => $id,
                ]);
            if ($isNewStart && $request['client_id'] !== null) {
                $pdo->prepare(
                    "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status)
                     VALUES (:client_id, :request_id, 'status_update', :message, 'system', 'sent')"
                )->execute([
                    'client_id' => $request['client_id'],
                    'request_id' => $id,
                    'message' => 'Your request ' . $request['reference_no'] . ' is now being processed.',
                ]);
            }
            sa_audit(
                'staff',
                (int) $user['id'],
                (string) $user['name'],
                'Request accepted and processing started',
                $request['reference_no']
            );
        }
        $stmt = $pdo->prepare(
            'SELECT processing_started_at, UNIX_TIMESTAMP(processing_started_at) AS processing_started_epoch,
                    processing_completed_at, UNIX_TIMESTAMP(processing_completed_at) AS processing_completed_epoch,
                    processing_duration_seconds, processing_staff_id, processing_staff_name
             FROM requests WHERE id = :id'
        );
        $stmt->execute(['id' => $id]);
        $timing = $stmt->fetch();
        $pdo->commit();
        return ['request_id' => $id, 'status' => $request['status']] + $timing;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function sa_complete_request_processing(array $data, string $status = 'Out for Release'): array
{
    $user = sa_internal_or_fail(['STAFF']);
    if (!in_array($status, ['Approved', 'Rejected', 'Out for Release'], true)) {
        throw new SaHttpException(422);
    }
    $id = sa_processing_request_id($data);
    $pdo = sa_db();
    sa_require_request_row_locks($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, client_id, reference_no, contact_number, status, processing_started_at,
                    processing_completed_at, processing_duration_seconds,
                    processing_staff_id, processing_staff_name
             FROM requests WHERE id = :id FOR UPDATE'
        );
        $stmt->execute(['id' => $id]);
        $request = $stmt->fetch();
        if (!$request) {
            throw new SaHttpException(404);
        }
        if ($request['processing_started_at'] === null) {
            throw new SaHttpException(409, 'Start processing before completing this request.');
        }
        if ($request['processing_staff_id'] === null ||
            (int) $request['processing_staff_id'] !== (int) $user['id']) {
            throw new SaHttpException(409, 'Only the staff member assigned to this request can complete it.');
        }
        if ($request['processing_completed_at'] === null) {
            if (in_array($request['status'], ['Approved', 'Rejected', 'Out for Release', 'Released', 'Timed Out'], true)) {
                throw new SaHttpException(409, 'This request already has a terminal status.');
            }
            $pdo->prepare(
                'UPDATE requests
                 SET status = :status,
                     processing_completed_at = CURRENT_TIMESTAMP,
                     processing_duration_seconds = TIMESTAMPDIFF(SECOND, processing_started_at, CURRENT_TIMESTAMP)
                 WHERE id = :id AND processing_completed_at IS NULL'
            )->execute(['status' => $status, 'id' => $id]);
            $duration = $pdo->prepare(
                'SELECT processing_completed_at, UNIX_TIMESTAMP(processing_completed_at) AS processing_completed_epoch,
                        processing_duration_seconds
                 FROM requests WHERE id = :id'
            );
            $duration->execute(['id' => $id]);
            $timing = $duration->fetch();
            $durationSeconds = (int) $timing['processing_duration_seconds'];
            $hours = intdiv($durationSeconds, 3600);
            $minutes = intdiv($durationSeconds % 3600, 60);
            $seconds = $durationSeconds % 60;
            $event = sprintf(
                'Request processing completed by %s (staff ID: %d) at %s. Final duration: %d hours, %d minutes, %d seconds.',
                (string) $user['name'],
                (int) $user['id'],
                (string) $timing['processing_completed_at'],
                $hours,
                $minutes,
                $seconds
            );
            $pdo->prepare(
                'INSERT INTO request_status_log (request_id, status, actor, sms_body)
                 VALUES (:id, :status, :actor, :message)'
            )->execute(['id' => $id, 'status' => $status, 'actor' => 'staff', 'message' => $event]);
            $pdo->prepare(
                'INSERT INTO activity_logs (user_id, actor_name, action, request_id)
                 VALUES (:user, :actor_name, :action, :request)'
            )
                ->execute([
                    'user' => $user['id'],
                    'actor_name' => $user['name'],
                    'action' => 'Completed request processing',
                    'request' => $id,
                ]);
            if ($request['client_id'] !== null) {
                $pdo->prepare(
                    "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status)
                     VALUES (:client_id, :request_id, 'status_update', :message, 'system', 'sent')"
                )->execute([
                    'client_id' => $request['client_id'],
                    'request_id' => $id,
                    'message' => 'Your request ' . $request['reference_no'] . ' is now ' . $status . '.',
                ]);
            }
            sa_audit('staff', (int) $user['id'], (string) $user['name'], 'Request processing completed', $request['reference_no']);
            $request['status'] = $status;
            $request['processing_completed_at'] = $timing['processing_completed_at'];
            $request['processing_completed_epoch'] = $timing['processing_completed_epoch'];
            $request['processing_duration_seconds'] = $timing['processing_duration_seconds'];
        }
        $pdo->commit();
        return [
            'request_id' => $id,
            'status' => $request['status'],
            'processing_started_at' => $request['processing_started_at'],
            'processing_completed_at' => $request['processing_completed_at'],
            'processing_completed_epoch' => $request['processing_completed_epoch'],
            'processing_duration_seconds' => $request['processing_duration_seconds'],
            'processing_staff_id' => $request['processing_staff_id'],
            'processing_staff_name' => $request['processing_staff_name'],
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

/** SMS is off unless the server sets SMART_ASSESS_SMS_ENABLED to 1/true/yes/on. */
function sa_sms_enabled(): bool
{
    $value = getenv('SMART_ASSESS_SMS_ENABLED');
    return $value !== false && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
}

/** Loads IprogSmsService if its file exists; false instead of a fatal error. */
function sa_sms_load_service(): bool
{
    if (!class_exists('IprogSmsService', false)) {
        $path = dirname(__DIR__) . '/iprog-sms.php';
        if (!is_file($path)) {
            return false;
        }
        require_once $path;
    }
    return class_exists('IprogSmsService', false);
}

/**
 * One IPROG SMS attempt, never retried. Returns 'sent' (IPROG accepted it; not
 * proof it reached the phone), 'failed' (definitely not sent: SMS not
 * configured, invalid/unsupported number, or IPROG refused it) or 'pending'
 * (outcome unknown: timeout, server error, unrecognised reply). The log line
 * holds only $context and the outcome, never the token, number or message.
 * $provider receives IPROG's message ID and the status it reported once
 * shortly after accepting (either may be null), so delivery can be looked up later.
 */
function sa_sms_deliver(string $phoneNumber, string $message, string $context, ?string &$staffReason = null, ?array &$provider = null): string
{
    $reason = null;
    $provider = ['message_id' => null, 'status' => null];
    try {
        if (!sa_sms_load_service()) {
            throw new RuntimeException('SMS service file missing.');
        }
        $service = IprogSmsService::fromEnvironment();
        $sent = $service->send($phoneNumber, $message);
        $provider['message_id'] = $sent['message_id'];
        // Accepted only means queued. Look once at what IPROG did with it; this
        // never sends again, and a problem here cannot undo the accepted send.
        $staffReason = 'It is queued at IPROG, which does not confirm it reached the phone.';
        try {
            usleep(1500000);
            $providerStatus = $sent['message_id'] !== null ? $service->messageStatus($sent['message_id']) : null;
        } catch (Throwable) {
            $providerStatus = null;
        }
        $provider['status'] = $providerStatus;
        if ($providerStatus !== null && preg_match('/^(failed|fail|rejected|undelivered|error|cancell?ed)$/', $providerStatus)) {
            // It was accepted, so "failed" here is not proof it can be sent again safely.
            $staffReason = 'IPROG accepted it, then reported it as ' . $providerStatus . '.';
            error_log('[SMART_ASSESS_SMS] ' . $context . '; outcome pending (IPROG reported the accepted message as ' . $providerStatus . ').');
            return 'pending';
        }
        if ($providerStatus === 'completed') {
            $staffReason = 'IPROG reports it as completed.';
        }
        return 'sent';
    } catch (IprogSmsException $exception) {
        $outcome = $exception->outcome() === IprogSmsException::REJECTED ? 'failed' : 'pending';
        $reason = $outcome === 'failed' ? 'IPROG did not accept it' : 'IPROG did not confirm it';
        $staffReason = $outcome === 'failed'
            ? sa_sms_failure_reason($exception->getMessage())
            : sa_sms_unconfirmed_reason($exception->getMessage());
    } catch (InvalidArgumentException) {
        $outcome = 'failed';
        $reason = 'invalid or unsupported recipient number or message';
        $staffReason = 'The phone number or message is not valid for SMS.';
    } catch (RuntimeException) {
        $outcome = 'failed';
        $reason = 'SMS service not configured or unavailable';
        $staffReason = 'The SMS service is not configured on the server. Nothing was sent.';
    } catch (Throwable) {
        $outcome = 'pending';
        $reason = 'unexpected error';
        $staffReason = 'An unexpected error happened during the send.';
    }
    error_log('[SMART_ASSESS_SMS] ' . $context . '; outcome ' . $outcome . ' (' . $reason . ').');
    return $outcome;
}

/**
 * Staff wording for an IPROG refusal. Known causes get fixed text; anything
 * else shows IPROG's own reason, which IprogSmsService has already stripped of
 * the token, phone number and message.
 */
function sa_sms_failure_reason(string $providerMessage): string
{
    $notSent = ' Nothing was sent.';
    if (preg_match('/\b(?:smart(?!\s+assess)|tnt)\b|shared sender/i', $providerMessage)) {
        return 'This is a Smart or TNT number. IPROG only delivers to those networks with an approved custom sender name on the IPROG account.' . $notSent;
    }
    if (preg_match('/sender/i', $providerMessage)) {
        return 'IPROG rejected the sender name. An administrator must check it in the IPROG account.' . $notSent;
    }
    if (preg_match('/invalid token|unauthori[sz]ed/i', $providerMessage)) {
        return 'IPROG says the API token on the server is invalid. An administrator must update it.' . $notSent;
    }
    if (preg_match('/credits?\b|insufficient|not enough/i', $providerMessage)) {
        return 'The IPROG account does not have enough credits. An administrator must top it up.' . $notSent;
    }
    if (str_contains($providerMessage, 'IPROG SMS request failed')) {
        return 'The server could not connect to IPROG.' . $notSent;
    }
    $detail = sa_sms_provider_detail($providerMessage);
    return 'IPROG refused it' . ($detail !== '' ? ': ' . rtrim($detail, '.') . '.' : '.') . $notSent;
}

/** IPROG's own reason from an IprogSmsException message (already stripped of the token, number and text). */
function sa_sms_provider_detail(string $providerMessage): string
{
    $position = strrpos($providerMessage, '): ');
    return $position === false ? '' : substr(trim(substr($providerMessage, $position + 3)), 0, 160);
}

/** Staff wording when IPROG's reply does not settle whether the SMS was taken. */
function sa_sms_unconfirmed_reason(string $providerMessage): string
{
    $detail = sa_sms_provider_detail($providerMessage);
    return $detail !== ''
        ? 'IPROG gave a reply SMART ASSESS does not recognise: ' . rtrim($detail, '.') . '.'
        : 'IPROG gave no clear answer.';
}

/** Unconfirmed staff SMS still holding back further SMS for this request. */
function sa_sms_unconfirmed_ids(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare(
        "SELECT id FROM notifications
         WHERE request_id = :request AND channel = 'sms' AND type = 'staff_message' AND delivery_status = 'pending'
         ORDER BY id"
    );
    $stmt->execute(['request' => $requestId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The only way past an unconfirmed SMS. Checking the IPROG account is not proof
 * by itself, so this needs the signed-in user's password, the typed reference,
 * a written reason and an acknowledgement of the duplicate risk. Refusals are
 * audited and rate-limited. Returns the reason.
 */
function sa_sms_authorize_override(array $user, array $request, array $data): string
{
    $tooMany = 'Too many override attempts from this connection. Wait 15 minutes and try again.';
    if (sa_drafts_enabled()) {
        sa_draft_rate_check('sms_override', 5, 15, $tooMany);
        sa_draft_rate_hit('sms_override');
    }
    $reason = trim((string) sa_text($data, 'override_reason', 500));
    if (strlen($reason) < 10) {
        throw new SaHttpException(422, 'Write the reason for overriding, at least 10 characters. Nothing was sent.');
    }
    if (strtoupper(trim((string) ($data['override_reference'] ?? ''))) !== strtoupper((string) $request['reference_no'])) {
        throw new SaHttpException(422, 'Type this request\'s reference number exactly to confirm. Nothing was sent.');
    }
    if (!filter_var($data['override_acknowledged'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        throw new SaHttpException(422, 'Tick the box to accept the risk of a duplicate SMS. Nothing was sent.');
    }
    $stmt = sa_db()->prepare('SELECT password_hash FROM users WHERE id = :id');
    $stmt->execute(['id' => $user['id']]);
    if (!password_verify((string) ($data['override_password'] ?? ''), (string) $stmt->fetchColumn())) {
        sa_audit('staff', (int) $user['id'], (string) $user['name'], 'SMS duplicate-risk override refused: wrong password', (string) $request['reference_no']);
        throw new SaHttpException(403, 'That password is not correct. Nothing was sent.');
    }
    return $reason;
}

/**
 * Where the Gmail settings live (same rule as gmail-mailer.php):
 * SMART_ASSESS_GMAIL_DIR, else $HOME/.config/smart-assess. Null when neither is set.
 */
function sa_email_config_dir(): ?string
{
    $configDir = getenv('SMART_ASSESS_GMAIL_DIR');
    if ($configDir === false || trim($configDir) === '') {
        $home = getenv('HOME');
        return $home ? $home . '/.config/smart-assess' : null;
    }
    return rtrim($configDir, '/');
}

/** True when the Gmail OAuth client and token files are readable, so an email can be attempted. */
function sa_email_configured(): bool
{
    $dir = sa_email_config_dir();
    return $dir !== null && is_readable($dir . '/gmail-token.json') && is_readable($dir . '/google-oauth-client.json')
        && is_file(dirname(__DIR__) . '/gmail-mailer.php');
}

/**
 * One staff-written email through Gmail: 'sent' when Gmail accepted it,
 * 'failed' otherwise. Logs the context and a fixed reason only, never the
 * address, message or credentials. Never throws.
 */
function sa_email_deliver(array $details, string $context, ?string &$staffReason = null): string
{
    try {
        $mailerPath = dirname(__DIR__) . '/gmail-mailer.php';
        if (!is_file($mailerPath)) {
            throw new RuntimeException('[mailer] Mailer file is missing.');
        }
        $send = require $mailerPath;
        $send($details);
        return 'sent';
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
        $reason = str_starts_with($message, '[mailer] ')
            ? substr($message, 9)
            : get_class($exception) . ' (code ' . (int) $exception->getCode() . ')';
        error_log('[SMART_ASSESS_EMAIL] ' . $context . '; email failed: ' . $reason);
        $staffReason = str_starts_with($message, '[mailer] ') ? $reason : 'The email service failed on the server.';
        return str_contains($message, 'did not confirm') ? 'pending' : 'failed';
    }
}

/**
 * Automatic confirmation SMS. Plain text, one SMS part (at most 160 basic
 * characters with the longest reference), and no web link: Globe blocks SMS
 * that contain links.
 */
const SA_CONFIRMATION_SMS = 'SMART ASSESS: We received your request %s. Keep this reference number to track it on the SMART ASSESS website. - Mabini Assessor\'s Office';

/** Category shown in the Staff notification history for automatic confirmations. */
const SA_CONFIRMATION_CATEGORY = 'Submission Confirmation';

/**
 * Queues the automatic confirmation of a new submission: one SMS to the
 * request's mobile number and, when an email address was given, one email.
 * Called inside the submission's transaction, so a confirmation exists only
 * for a request that was really saved. Nothing is sent here: the sender runs
 * after the response (sa_confirmation_kick()), so the client never waits for
 * IPROG or Gmail. A channel that is not set up is skipped. Returns the number
 * of confirmations queued (0 before database update 20261113 has run, or when
 * SMART_ASSESS_SUBMISSION_CONFIRMATION is 0).
 */
function sa_confirmation_queue(PDO $pdo, int $requestId, ?int $clientId, string $reference, string $phone, ?string $email): int
{
    $setting = strtolower(trim((string) getenv('SMART_ASSESS_SUBMISSION_CONFIRMATION')));
    if (in_array($setting, ['0', 'false', 'off', 'no'], true) || !sa_notification_tracking_available()) {
        return 0;
    }
    $channels = [];
    if (sa_sms_enabled() && sa_sms_load_service()) {
        try {
            IprogSmsService::fromEnvironment();
            IprogSmsService::normalizePhoneNumber($phone);
            $channels['sms'] = sprintf(SA_CONFIRMATION_SMS, $reference);
        } catch (Throwable) {
            // No valid mobile number or no SMS setup: no confirmation SMS.
        }
    }
    if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) && sa_email_configured()) {
        $channels['email'] = 'Confirmation email: we received your request ' . $reference . '.';
    }
    $hasCategory = sa_has_column('request_status_log', 'sms_category');
    $hasDelivery = sa_has_column('request_status_log', 'delivery_status');
    foreach ($channels as $channel => $message) {
        $pdo->prepare(
            'INSERT INTO request_status_log (request_id, status, actor, sms_body' . ($hasDelivery ? ', delivery_status' : '') . ($hasCategory ? ', sms_category' : '') . ")
             VALUES (:request, 'Received', :actor, :body" . ($hasDelivery ? ", 'pending'" : '') . ($hasCategory ? ', :category' : '') . ')'
        )->execute(['request' => $requestId, 'actor' => $channel === 'email' ? 'auto_email' : 'auto_sms', 'body' => $message]
            + ($hasCategory ? ['category' => SA_CONFIRMATION_CATEGORY] : []));
        $logId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status, send_state, status_log_id)
             VALUES (:client, :request, 'submission_confirmation', :message, :channel, 'pending', 'queued', :log)"
        )->execute(['client' => $clientId, 'request' => $requestId, 'message' => $message, 'channel' => $channel, 'log' => $logId]);
    }
    return count($channels);
}

/**
 * Starts the confirmation sender (bin/send-submission-confirmations.php) in the
 * background for one request and returns at once. Where proc_open is disabled
 * (shared hosting), it sends them in this process after the response is
 * flushed. If that fails, the confirmations stay queued and the next sender
 * run (any later submission) sends them. Never throws.
 */
function sa_confirmation_kick(int $requestId): void
{
    $app = dirname(__DIR__);
    $script = $app . '/bin/send-submission-confirmations.php';
    $php = (string) (getenv('SMART_ASSESS_PHP_CLI') ?: '/usr/bin/php');
    if (!function_exists('proc_open') || !is_file($script) || !is_executable($php)) {
        // Shared hosting (Hostinger) disables proc_open: send in this process instead,
        // after the response has gone to the client, so the client still never waits.
        register_shutdown_function(static function () use ($app, $requestId): void {
            foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
                if (function_exists($finish)) {
                    $finish();
                    break;
                }
            }
            ignore_user_abort(true);
            @set_time_limit(120);
            try {
                require_once $app . '/app/services/SubmissionConfirmation.php';
                SubmissionConfirmation::run(sa_db(), $requestId, $app . '/iprog-sms.php', $app . '/gmail-mailer.php');
            } catch (Throwable $exception) {
                error_log('[SMART_ASSESS_CONFIRM] In-process send failed for request ID ' . $requestId . ': ' . get_class($exception) . '; it stays queued.');
            }
        });
        return;
    }
    $command = escapeshellarg($php) . ' -d display_errors=0 -d log_errors=1 -d error_log=' . escapeshellarg($app . '/logs/confirmations.log')
        . ' ' . escapeshellarg($script) . ' --request=' . $requestId . ' </dev/null >/dev/null 2>&1 &';
    try {
        $process = @proc_open(['/bin/sh', '-c', $command], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (is_resource($process)) {
            proc_close($process);   // returns as soon as the shell has put the sender in the background
            return;
        }
    } catch (Throwable) {
    }
    error_log('[SMART_ASSESS_CONFIRM] Could not start the confirmation sender for request ID ' . $requestId . '; it stays queued.');
}

/**
 * Can email be sent right now? Reads the configuration the web server really
 * has and asks Google to confirm the authorization (refreshing an expired
 * access token), without sending. Reports fixed text only. Never throws.
 *
 * @return array{ready:bool, message:string}
 */
function sa_email_status(): array
{
    $dir = sa_email_config_dir();
    if ($dir === null) {
        return ['ready' => false, 'message' => 'Email is not set up: SMART_ASSESS_GMAIL_DIR is not set on the web server.'];
    }
    if (!sa_email_configured()) {
        return ['ready' => false, 'message' => 'Email is not set up: the web server cannot read the Gmail OAuth client and token files in its Gmail settings folder.'];
    }
    $reason = null;
    try {
        $check = require dirname(__DIR__) . '/gmail-mailer.php';
        $check(['check_only' => true]);
        return ['ready' => true, 'message' => 'Gmail is authorized and ready.'];
    } catch (Throwable $exception) {
        $reason = $exception->getMessage();
    }
    error_log('[SMART_ASSESS_EMAIL] Status check failed: ' . (str_starts_with($reason, '[mailer] ') ? substr($reason, 9) : 'unexpected error'));
    return ['ready' => false, 'message' => str_starts_with($reason, '[mailer] ') ? substr($reason, 9) : 'The email service failed on the server.'];
}

/**
 * Can SMS be sent right now? Reads the web server's real configuration and
 * asks IPROG about the token and credits, without sending or spending
 * anything. Reports fixed text only, never the token. Never throws.
 *
 * @return array{ready:bool, message:string, credits:?int, warning?:bool}
 */
function sa_sms_status(): array
{
    $problem = static fn (string $message): array => ['ready' => false, 'message' => $message, 'credits' => null];
    if (!sa_sms_enabled()) {
        return $problem('SMS is turned off: SMART_ASSESS_SMS_ENABLED is not set to 1 on the web server.');
    }
    if (!sa_has_column('request_status_log', 'delivery_status') || !sa_has_column('request_status_log', 'sms_sent_by_id')) {
        return $problem('SMS is not set up: the database update 20261019_add_sms_delivery_status.sql has not been run.');
    }
    if (!sa_sms_load_service()) {
        return $problem('SMS is not set up: the SMS service file is missing.');
    }
    if (!function_exists('curl_init')) {
        return $problem('SMS is not set up: the PHP cURL extension is not installed on the web server.');
    }
    try {
        $account = IprogSmsService::fromEnvironment()->accountStatus();
    } catch (RuntimeException) {
        return $problem('SMS is not set up: IPROG_API_TOKEN is not set on the web server.');
    } catch (Throwable) {
        return ['ready' => true, 'warning' => true, 'message' => 'The server could not check IPROG just now. SMS may fail.', 'credits' => null];
    }
    if ($account['token_ok'] === false) {
        return $problem('IPROG says the API token on the server is invalid. An administrator must update it.');
    }
    if (!$account['reachable']) {
        return ['ready' => true, 'warning' => true, 'credits' => null, 'message' => 'The server could not reach IPROG to check the token and credits. SMS may fail.'];
    }
    if ($account['credits'] === null) {
        return ['ready' => true, 'warning' => true, 'credits' => null, 'message' => 'IPROG answered but did not confirm the token or credit balance. SMS may fail.'];
    }
    if ($account['credits'] < 1) {
        return ['ready' => false, 'credits' => $account['credits'], 'message' => 'The IPROG account has 0 credits. An administrator must top it up before SMS can be sent.'];
    }
    // IPROG has no API for the account's sender name, so this cannot be checked here.
    return ['ready' => true, 'credits' => $account['credits'], 'message' => 'IPROG accepted the token. Credits: ' . $account['credits']
        . '. Smart and TNT numbers also need an approved custom sender name on the IPROG account, which cannot be checked from here.'];
}

/** Service status for the Notifications page (staff only). */
function sa_notification_status(): array
{
    sa_internal_or_fail(['STAFF']);
    return ['sms' => sa_sms_status(), 'email' => sa_email_status()];
}

/**
 * Staff notification to one client, by SMS (IPROG) and/or email (Gmail).
 * This is the ONLY place the system sends SMS or email: status changes and
 * submissions never do. Every channel is checked before anything is sent, so
 * a setup problem never leaves the client with half a notification. Each
 * attempt is recorded as 'pending' first, then updated: 'sent' (accepted by
 * IPROG/Gmail; not proof of delivery), 'failed', or 'pending' (unconfirmed).
 * The same message to the same request is refused for 10 minutes after a
 * confirmed send. Unconfirmed outcomes block further sends on that channel
 * until reviewed (SMS has a separately audited override).
 * The recipient is always the selected request's own contact_number and email.
 * Nothing in the submitted form can supply or change a destination.
 * Tokens and message text are never logged or returned; numbers and addresses
 * are never logged, and are returned to staff masked.
 */
function sa_send_notification(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $pdo = sa_db();
    $requestId = filter_var($data['request_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$requestId && isset($data['request_ref'])) {
        $lookup = $pdo->prepare('SELECT id FROM requests WHERE reference_no = :ref');
        $lookup->execute(['ref' => strtoupper(trim((string) $data['request_ref']))]);
        $requestId = filter_var($lookup->fetchColumn(), FILTER_VALIDATE_INT);
    }
    $message = trim((string) sa_text($data, 'message', 2000, true));
    $category = sa_notification_category($data);
    if (!$requestId) {
        throw new SaHttpException(422, 'Select a valid request reference number.');
    }
    if ($message === '' || strlen($message) > 1000) {
        throw new SaHttpException(422, 'The message is too long. Shorten it to about 1,000 characters (fewer if it has accented letters) and try again.');
    }
    $isChecked = static fn (mixed $value): bool => in_array(strtolower(trim((string) $value)), ['1', 'true', 'on', 'yes'], true);
    // channel_choice marks a form with the SMS/email checkboxes (unticked boxes are not submitted).
    $hasChannelChoice = array_key_exists('channel_choice', $data) || array_key_exists('send_sms', $data) || array_key_exists('send_email', $data);
    $channels = [];
    if (!$hasChannelChoice || $isChecked($data['send_sms'] ?? '')) {
        $channels[] = 'sms';   // older pages without the choice sent SMS only
    }
    if ($isChecked($data['send_email'] ?? '')) {
        $channels[] = 'email';
    }
    if ($channels === []) {
        throw new SaHttpException(422, 'Choose SMS, email, or both before sending.');
    }

    $stmt = $pdo->prepare(
        'SELECT id, client_id, status, reference_no, flow, contact_number, email, first_name, last_name
         FROM requests WHERE id = :id'
    );
    $stmt->execute(['id' => $requestId]);
    $request = $stmt->fetch();
    if (!$request) {
        throw new SaHttpException(404, 'The selected request was not found.');
    }
    // An ID and a reference that disagree could reach the wrong client: send to neither.
    $submittedRef = strtoupper(trim((string) ($data['request_ref'] ?? $data['requestRef'] ?? '')));
    if ($submittedRef !== '' && $submittedRef !== strtoupper((string) $request['reference_no'])) {
        throw new SaHttpException(422, 'The request ID and reference number do not match, so nothing was sent. Reload the page and try again.');
    }
    if (!sa_category_fits_flow($category, (string) $request['flow'])) {
        throw new SaHttpException(422, 'That rejection category does not apply to this type of request, so nothing was sent. Choose a category for this request.');
    }

    // Check every chosen channel before sending anything.
    $hasDeliveryColumns = sa_has_column('request_status_log', 'delivery_status') && sa_has_column('request_status_log', 'sms_sent_by_id');
    if (in_array('sms', $channels, true)) {
        if (!$hasDeliveryColumns) {
            throw new SaHttpException(503, 'SMS sending is not set up yet: the database update for SMS delivery status has not been run. Contact the administrator.');
        }
        if (!sa_sms_enabled()) {
            throw new SaHttpException(503, 'SMS sending is currently turned off. Nothing was sent. Contact the administrator, or send by email only.');
        }
        try {
            if (!sa_sms_load_service()) {
                throw new RuntimeException('SMS service file missing.');
            }
            IprogSmsService::fromEnvironment();
            IprogSmsService::normalizePhoneNumber((string) $request['contact_number']);
        } catch (InvalidArgumentException) {
            throw new SaHttpException(422, 'This request does not have a valid Philippine mobile number, so nothing was sent. Check the contact number, or send by email only.');
        } catch (RuntimeException) {
            throw new SaHttpException(503, 'SMS sending is not set up yet: the SMS service is not configured on the server. Nothing was sent.');
        }
    }
    if (in_array('email', $channels, true)) {
        if (!filter_var((string) ($request['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            throw new SaHttpException(422, 'This request has no valid email address, so nothing was sent. Send by SMS only.');
        }
        if (!sa_email_configured()) {
            throw new SaHttpException(503, 'Email sending is not set up on the server yet, so nothing was sent. Contact the administrator, or send by SMS only.');
        }
        $emailStatus = sa_email_status();
        if (!$emailStatus['ready']) {
            throw new SaHttpException(503, $emailStatus['message'] . ' Nothing was sent. You can send by SMS only.');
        }
    }

    // One send at a time per request, and no repeat of the same message.
    $lockName = 'sa_notify_' . (int) $requestId;
    if ((int) $pdo->query('SELECT GET_LOCK(' . $pdo->quote($lockName) . ', 10)')->fetchColumn() !== 1) {
        throw new SaHttpException(409, 'Another notification for this request is being sent. Wait a moment, then check the history before trying again.');
    }
    try {
        // An SMS that may already have gone out holds back every further SMS for
        // this request, whatever the wording and however long ago.
        $overrideIds = [];
        $overrideReason = null;
        $unconfirmed = in_array('sms', $channels, true) ? sa_sms_unconfirmed_ids($pdo, (int) $requestId) : [];
        $wantsOverride = filter_var($data['override_unconfirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($unconfirmed !== [] && !$wantsOverride) {
            throw new SaHttpException(409, 'An earlier SMS for this request has an unconfirmed outcome and may already have reached the client, so no further SMS can be sent for it. Nothing was sent. Check the IPROG account. You can still send by email only.', 'sms_unconfirmed');
        }
        if ($wantsOverride) {
            if ($unconfirmed === []) {
                throw new SaHttpException(409, 'This request has no unconfirmed SMS to override. Nothing was sent.');
            }
            $overrideReason = sa_sms_authorize_override($user, $request, $data);
            $overrideIds = $unconfirmed;
        }

        if (in_array('email', $channels, true)) {
            $pendingEmail = $pdo->prepare(
                "SELECT id FROM notifications
                 WHERE request_id = :request AND type = 'staff_message'
                   AND channel = 'email' AND delivery_status = 'pending'
                 ORDER BY id LIMIT 1"
            );
            $pendingEmail->execute(['request' => $requestId]);
            if ($pendingEmail->fetchColumn() !== false) {
                throw new SaHttpException(
                    409,
                    'An earlier email for this request has an unconfirmed outcome and may already have reached the client, so no further email can be sent for it. Nothing was sent. Check the office Gmail Sent folder first. You can still send by SMS only.',
                    'email_unconfirmed'
                );
            }
        }

        $placeholders = implode(', ', array_map(static fn (string $c): string => $pdo->quote($c), $channels));
        $excludeOverridden = $overrideIds === [] ? '' : ' AND id NOT IN (' . implode(', ', $overrideIds) . ')';
        $recent = $pdo->prepare(
            "SELECT channel FROM notifications
             WHERE request_id = :request AND type = 'staff_message' AND message = :message$excludeOverridden
               AND channel IN ($placeholders) AND delivery_status IN ('sent', 'pending')
               AND created_at >= NOW() - INTERVAL 10 MINUTE
             LIMIT 1"
        );
        $recent->execute(['request' => $requestId, 'message' => $message]);
        $repeated = $recent->fetchColumn();
        if ($repeated !== false) {
            throw new SaHttpException(409, 'This same message was already ' . ($repeated === 'email' ? 'sent by email' : 'accepted for SMS')
                . ' in the last 10 minutes, so it was not sent again. Check the history, or change the message if a new one is needed.');
        }

        $outcomes = [];
        foreach ($channels as $channel) {
            // Record the attempt first (one transaction). If this fails, nothing is sent.
            $pdo->beginTransaction();
            try {
                if ($channel === 'sms' && $overrideIds !== []) {
                    // Released only together with this attempt being recorded. The old
                    // rows keep their "pending" status; only their hold is released.
                    $pdo->exec("UPDATE notifications SET type = 'staff_message_overridden' WHERE id IN (" . implode(', ', $overrideIds) . ')');
                    $pdo->prepare(
                        "INSERT INTO request_status_log (request_id, status, actor, sms_body)
                         VALUES (:request_id, :status, 'staff', :body)"
                    )->execute([
                        'request_id' => $requestId,
                        'status' => $request['status'],
                        'body' => 'Duplicate-risk SMS override by ' . (string) $user['name'] . ' (unconfirmed SMS record ' . implode(', ', $overrideIds) . '): ' . $overrideReason,
                    ]);
                    sa_audit('staff', (int) $user['id'], (string) $user['name'], substr('SMS duplicate-risk override: ' . $overrideReason, 0, 120),
                        substr($request['reference_no'] . '; unconfirmed SMS record ' . implode(', ', $overrideIds), 0, 150));
                }
                $pdo->prepare(
                    "INSERT INTO notifications (client_id, request_id, type, message, channel, delivery_status)
                     VALUES (:client, :request, 'staff_message', :message, :channel, 'pending')"
                )->execute(['client' => $request['client_id'], 'request' => $requestId, 'message' => $message, 'channel' => $channel]);
                $notificationId = (int) $pdo->lastInsertId();
                $columns = 'request_id, status, actor, sms_body';
                $values = ':request_id, :status, :actor, :message';
                $params = ['request_id' => $requestId, 'status' => $request['status'], 'actor' => $channel === 'email' ? 'email' : 'staff', 'message' => $message];
                if ($hasDeliveryColumns) {
                    $columns .= ', delivery_status, sms_sent_by_id';
                    $values .= ", 'pending', :sent_by";
                    $params['sent_by'] = (int) $user['id'];
                }
                if ($category !== null && sa_has_column('request_status_log', 'sms_category')) {
                    $columns .= ', sms_category';
                    $values .= ', :category';
                    $params['category'] = $category;
                }
                $pdo->prepare("INSERT INTO request_status_log ($columns) VALUES ($values)")->execute($params);
                $logId = (int) $pdo->lastInsertId();
                if (sa_notification_tracking_available()) {
                    // Links the history row to this attempt so IPROG's message ID can be shown with it.
                    $pdo->prepare('UPDATE notifications SET status_log_id = :log WHERE id = :id')
                        ->execute(['log' => $logId, 'id' => $notificationId]);
                }
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($outcomes === []) {
                    throw $exception;   // nothing has gone out on any channel
                }
                // An earlier channel has already gone out, so its result must still reach staff.
                error_log('[SMART_ASSESS_NOTIFY] Could not record the ' . $channel . ' attempt for request ID ' . (int) $requestId . '; it was not sent.');
                $outcomes[$channel] = ['status' => 'failed', 'notification_id' => null, 'reason' => 'It could not be recorded, so it was not sent.'];
                continue;
            }

            // One attempt only, outside any transaction.
            $context = 'request ID ' . (int) $requestId . '; staff_message ' . $channel;
            $reason = null;
            $provider = null;
            $outcome = $channel === 'sms'
                ? sa_sms_deliver((string) $request['contact_number'], $message, $context, $reason, $provider)
                : sa_email_deliver([
                    'email' => (string) $request['email'],
                    'first_name' => (string) $request['first_name'],
                    'last_name' => (string) $request['last_name'],
                    'reference_no' => (string) $request['reference_no'],
                    'message' => $message,
                ], $context, $reason);

            // Both records change together, so history and the duplicate check cannot disagree.
            $recorded = true;
            try {
                $pdo->beginTransaction();
                if ($hasDeliveryColumns) {
                    $pdo->prepare('UPDATE request_status_log SET delivery_status = :status WHERE id = :id')
                        ->execute(['status' => $outcome, 'id' => $logId]);
                }
                $pdo->prepare('UPDATE notifications SET delivery_status = :status WHERE id = :id')
                    ->execute(['status' => $outcome, 'id' => $notificationId]);
                if (is_array($provider) && sa_notification_tracking_available()) {
                    $pdo->prepare('UPDATE notifications SET provider_message_id = :mid, provider_status = :pst WHERE id = :id')
                        ->execute(['mid' => sa_provider_value($provider['message_id'] ?? null, 64), 'pst' => sa_provider_value($provider['status'] ?? null, 30), 'id' => $notificationId]);
                }
                $pdo->commit();
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $recorded = false;
                error_log('[SMART_ASSESS_NOTIFY] Could not save the ' . $channel . ' outcome; log ID ' . $logId . ' remains pending; outcome ' . $outcome . '.');
            }
            try {
                sa_audit('staff', (int) $user['id'], (string) $user['name'], ($channel === 'sms' ? 'Client SMS ' : 'Client email ') . match ($outcome) {
                    'sent' => $channel === 'sms' ? 'accepted by IPROG' : 'accepted by Gmail',
                    'failed' => 'not sent',
                    default => 'outcome unconfirmed',
                }, (string) $requestId);
            } catch (Throwable) {
                error_log('[SMART_ASSESS_NOTIFY] Could not write the audit entry; log ID ' . $logId . '.');
            }
            $outcomes[$channel] = ['status' => $recorded ? $outcome : 'pending', 'notification_id' => $notificationId, 'reason' => $reason];
        }
    } finally {
        try {
            $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockName) . ')');
        } catch (Throwable) {
            // The lock ends with the connection. This must not hide the send results.
            error_log('[SMART_ASSESS_NOTIFY] Could not release the send lock for request ID ' . (int) $requestId . '.');
        }
    }

    $lines = ['Request ' . $request['reference_no'] . '.'];
    $smsTo = 'SMS to ' . sa_mask_phone((string) $request['contact_number']);
    $emailTo = 'Email to ' . sa_mask_email((string) $request['email']);
    if (isset($outcomes['sms'])) {
        $lines[] = match ($outcomes['sms']['status']) {
            'sent' => $smsTo . ': accepted by IPROG. ' . ($outcomes['sms']['reason'] ?? ''),
            'failed' => $smsTo . ': NOT sent. ' . ($outcomes['sms']['reason'] ?? 'IPROG did not accept it.'),
            default => $smsTo . ': outcome unconfirmed. ' . ($outcomes['sms']['reason'] ?? 'IPROG gave no clear answer.')
                . ' It may have reached the client, so further SMS for this request are blocked. Check the IPROG account.',
        };
    }
    if (isset($outcomes['email'])) {
        $lines[] = match ($outcomes['email']['status']) {
            'sent' => $emailTo . ': accepted by Gmail for sending.',
            'failed' => $emailTo . ': NOT sent. ' . ($outcomes['email']['reason'] ?? 'Gmail did not accept it.'),
            default => $emailTo . ': outcome unconfirmed. Check the Sent folder of the office Gmail account before sending again.',
        };
    }
    $statuses = array_column($outcomes, 'status');
    $overall = in_array('failed', $statuses, true) ? 'failed' : (in_array('pending', $statuses, true) ? 'pending' : 'sent');

    return [
        'request_id' => (int) $requestId,
        'reference_no' => (string) $request['reference_no'],
        'channels' => array_map(static fn (array $o): string => $o['status'], $outcomes),
        'delivery_status' => $overall,
        'feedback' => implode(' ', $lines),
    ];
}

/** The request a Staff AI action refers to, by reference number. */
function sa_ai_request(PDO $pdo, array $data): array
{
    $reference = strtoupper(trim((string) ($data['reference'] ?? '')));
    if (!preg_match('/^(?:DR|LT)-\d{4}-[A-Z0-9]{1,12}(?:-[1-9])?$/', $reference)) {
        throw new SaHttpException(422, 'Select a valid request.');
    }
    $stmt = $pdo->prepare('SELECT id, reference_no FROM requests WHERE reference_no = :ref');
    $stmt->execute(['ref' => $reference]);
    $request = $stmt->fetch();
    if (!$request) {
        throw new SaHttpException(404, 'The selected request was not found.');
    }
    return $request;
}

/**
 * Staff: run the AI document check for a request (again). The check is advice
 * for Staff; it never changes the request's status.
 */
function sa_ai_verification_requeue(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $pdo = sa_db();
    if (!AiVerification::available($pdo)) {
        throw new SaHttpException(503, 'AI document checking is not set up on this server yet.');
    }
    $request = sa_ai_request($pdo, $data);
    $outcome = AiVerification::requeue($pdo, (int) $request['id']);
    if ($outcome === AiVerification::INELIGIBLE_NOT_ENABLED) {
        throw new SaHttpException(503, 'AI document checking is not enabled: the Privacy Policy effective date has not been set on this server.');
    }
    if ($outcome === AiVerification::INELIGIBLE_BEFORE_EFFECTIVE_DATE) {
        throw new SaHttpException(409, 'This request was submitted before the Privacy Policy described the AI document check, so it cannot be checked by AI. Inspect its documents manually.');
    }
    if ($outcome === 'in_progress') {
        throw new SaHttpException(409, 'The AI check for this request is running now. Wait for it to finish, then reload the page.');
    }
    sa_audit('staff', (int) $user['id'], (string) $user['name'], 'AI document check queued', (string) $request['reference_no']);
    return ['queued' => true];
}

/**
 * Staff: record that they have looked at a finished AI check. Only after this Staff
 * member has opened every uploaded original of the request (request-file.php records
 * each opening), because the AI can be wrong and the originals decide.
 */
function sa_ai_verification_reviewed(array $data): array
{
    $user = sa_internal_or_fail(['STAFF']);
    $pdo = sa_db();
    if (!AiVerification::available($pdo)) {
        throw new SaHttpException(503, 'AI document checking is not set up on this server yet.');
    }
    $request = sa_ai_request($pdo, $data);
    $appRoot = dirname(__DIR__);
    $outcome = AiVerification::markReviewed($pdo, (int) $request['id'], (int) $user['id'], $appRoot);
    if ($outcome === AiVerification::REVIEW_TRACKING_NOT_SET_UP) {
        throw new SaHttpException(503, 'Recording which original documents Staff have opened is not set up on this server yet, so the AI check cannot be marked as reviewed.');
    }
    $originals = AiVerification::originalsToOpen($pdo, (int) $request['id'], (int) $user['id'], $appRoot);
    $unavailable = count($originals['unavailable']);
    $unavailableNote = $unavailable > 0 ? ' ' . $unavailable . ' original(s) cannot be opened (missing from storage or an unsupported file type) and do not block this; obtain them another way.' : '';
    if ($outcome === AiVerification::REVIEW_ORIGINALS_NOT_OPENED) {
        throw new SaHttpException(409, 'Open every original document of this request before marking the AI check as reviewed ('
            . count($originals['unopened']) . ' not opened by you yet). The AI can be wrong; the original documents decide.' . $unavailableNote);
    }
    if ($outcome !== AiVerification::REVIEWED) {
        throw new SaHttpException(409, 'There is no finished AI check for this request to mark as reviewed.');
    }
    sa_audit('staff', (int) $user['id'], (string) $user['name'], 'AI document check reviewed', (string) $request['reference_no']);
    return ['reviewed' => true, 'unavailable_originals' => $unavailable];
}

function sa_lookup_request_owner(array $data): array
{
    sa_internal_or_fail(['STAFF']);
    $reference = strtoupper((string) sa_text($data, 'reference', 30, true));
    $stmt = sa_db()->prepare(
        'SELECT r.is_owner, r.first_name, r.middle_name, r.last_name, r.contact_number, r.email,
                c.first_name AS client_first_name, c.last_name AS client_last_name
         FROM requests r
         LEFT JOIN clients c ON c.id = r.client_id
         WHERE r.reference_no = :reference
         LIMIT 1'
    );
    $stmt->execute(['reference' => $reference]);
    $request = $stmt->fetch();
    if (!$request) {
        return ['ownerName' => 'Owner name unavailable', 'ownerType' => null, 'contactNumber' => null, 'email' => null];
    }
    // Recipient details shown on the notification form (staff only).
    $contact = ['contactNumber' => trim((string) ($request['contact_number'] ?? '')) ?: null,
                'email' => trim((string) ($request['email'] ?? '')) ?: null,
                // Whose contact details these are; can differ from a client account holder.
                'recipientName' => trim(trim((string) ($request['first_name'] ?? '')) . ' ' . trim((string) ($request['last_name'] ?? ''))) ?: null,
                // The full name exactly as the client entered it on this request (shown to Staff as is).
                'submittedName' => trim(implode(' ', array_filter([
                    trim((string) ($request['first_name'] ?? '')),
                    trim((string) ($request['middle_name'] ?? '')),
                    trim((string) ($request['last_name'] ?? '')),
                ], static fn(string $part): bool => $part !== ''))) ?: null];

    $isOwner = filter_var($request['is_owner'], FILTER_VALIDATE_BOOLEAN);
    if ($isOwner) {
        $ownerName = trim(implode(' ', array_filter([
            trim((string) ($request['first_name'] ?? '')),
            trim((string) ($request['middle_name'] ?? '')),
            trim((string) ($request['last_name'] ?? '')),
        ], static fn(string $part): bool => $part !== '')));
        if ($ownerName !== '') {
            return ['ownerName' => $ownerName, 'ownerType' => 'Property owner'] + $contact;
        }
    } else {
        $clientName = trim(implode(' ', array_filter([
            trim((string) ($request['client_first_name'] ?? '')),
            trim((string) ($request['client_last_name'] ?? '')),
        ], static fn(string $part): bool => $part !== '')));
        if ($clientName !== '') {
            return ['ownerName' => $clientName, 'ownerType' => 'Client'] + $contact;
        }
    }
    // Not the owner and no client account: the applicant on the request is the recipient.
    $applicant = trim(implode(' ', array_filter([
        trim((string) ($request['first_name'] ?? '')),
        trim((string) ($request['middle_name'] ?? '')),
        trim((string) ($request['last_name'] ?? '')),
    ], static fn(string $part): bool => $part !== '')));
    return ['ownerName' => $applicant !== '' ? $applicant : 'Owner name unavailable', 'ownerType' => $applicant !== '' ? 'Applicant' : null] + $contact;
}

function sa_generate_ai_message(array $data): array
{
    $generationType = (string) ($data['generation_type'] ?? '');
    if ($generationType === 'notification') {
        sa_internal_or_fail(['STAFF']);
    } elseif ($generationType === 'announcement') {
        sa_internal_or_fail(['DEPARTMENT_HEAD']);
    } else {
        throw new SaHttpException(422, 'Choose a supported message type.');
    }

    $topic = sa_text($data, 'topic', 200, true);
    $details = sa_text($data, 'details', 1000) ?? '';
    $ollamaUrl = getenv('SMART_ASSESS_OLLAMA_URL');
    $ollamaUrl = $ollamaUrl === false || trim($ollamaUrl) === ''
        ? 'http://127.0.0.1:11434'
        : rtrim(trim($ollamaUrl), '/');
    $urlParts = parse_url($ollamaUrl);
    $ollamaHost = strtolower(trim((string) ($urlParts['host'] ?? ''), '[]'));
    if (!is_array($urlParts) ||
        !in_array(strtolower((string) ($urlParts['scheme'] ?? '')), ['http', 'https'], true) ||
        $ollamaHost === '' ||
        isset($urlParts['user']) || isset($urlParts['pass']) ||
        isset($urlParts['query']) || isset($urlParts['fragment']) ||
        (isset($urlParts['path']) && $urlParts['path'] !== '' && $urlParts['path'] !== '/')) {
        throw new SaHttpException(503, 'AI message generation is unavailable. You can enter the message manually.');
    }
    if (strtolower((string) ($urlParts['scheme'] ?? '')) === 'http' &&
        !in_array($ollamaHost, ['127.0.0.1', 'localhost', '::1'], true)) {
        throw new SaHttpException(503, 'AI message generation requires HTTPS for non-local endpoints. You can enter the message manually.');
    }
    if (!function_exists('curl_init')) {
        throw new SaHttpException(503, 'AI message generation is unavailable. You can enter the message manually.');
    }

    $isNotification = $generationType === 'notification';
    $lastProblem = 'no usable text';
    // Retry until the draft is Filipino and keeps every number/reference
    // exactly as staff provided it; otherwise fail safely (nothing is shown).
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $message = sa_ollama_generate(
            $ollamaUrl,
            sa_filipino_system_prompt($isNotification),
            sa_filipino_user_prompt($isNotification, $topic, $details, $attempt > 1 ? $lastProblem : null),
            $attempt === 1 ? 0.2 : 0.1
        );
        $message = sa_clean_ai_message($message);
        $maximumLength = $isNotification ? 2000 : 6000;
        if ($message === '' || mb_strlen($message) > $maximumLength) {
            $lastProblem = 'no usable text';
            continue;
        }
        if (preg_match('/\[[^\]]{1,60}\]|\{[^}]{1,60}\}|<[^>]{1,60}>/u', $message)) {
            $lastProblem = 'it contained placeholder text in brackets instead of real information';
            continue;
        }
        if (!sa_is_filipino_text($message)) {
            $lastProblem = 'it was not written in Filipino';
            continue;
        }
        $changed = sa_changed_identifiers($message, $topic . ' ' . $details);
        if ($changed !== []) {
            $lastProblem = 'it changed or invented these numbers/references: ' . implode(', ', $changed);
            continue;
        }
        // Small models like to add "bukas" before the day staff gave ("bukas,
        // Biyernes"); drop just that word and keep the real day.
        $message = preg_replace('/\b(?:bukas|mamaya)\s*[,(]?\s*(?=(?:Lunes|Martes|Miyerkules|Miyerkoles|Huwebes|Biyernes|Sabado|Linggo)\b)/iu', '', $message) ?? $message;
        // ...or to write "bukas" in place of the one day staff gave.
        $givenDays = array_values(array_filter(sa_time_word_hints($topic . ' ' . $details),
            static fn ($f) => in_array($f, ['Lunes', 'Martes', 'Miyerkules', 'Huwebes', 'Biyernes', 'Sabado', 'Linggo'], true)));
        if (count($givenDays) === 1 && !preg_match('/\btomorrow\b/i', $topic . ' ' . $details) &&
            !preg_match('/\b' . $givenDays[0] . '\b/iu', $message)) {
            $message = preg_replace('/\bbukas\b/iu', 'sa ' . $givenDays[0], $message, 1) ?? $message;
            $message = preg_replace('/\bsa sa\b/iu', 'sa', $message) ?? $message;
        }
        $invented = sa_invented_time_words($message, $topic . ' ' . $details);
        if ($invented !== []) {
            $lastProblem = 'it added days or dates that were not given: ' . implode(', ', $invented);
            continue;
        }
        $missing = sa_changed_identifiers($topic . ' ' . $details, $message, true);
        if ($missing !== []) {
            $lastProblem = 'it left out these dates/numbers/references: ' . implode(', ', $missing);
            continue;
        }
        return ['message' => $message];
    }
    error_log('[SMART_ASSESS] AI generation rejected after 3 attempts: ' . $lastProblem);
    throw new SaHttpException(503, 'The AI could not write a suitable Filipino message this time. Please try again or type the message manually.');
}

/** Language and tone rules shared by every AI-generated client-facing text. */
function sa_filipino_system_prompt(bool $isNotification): string
{
    $kind = $isNotification
        ? 'isang maikling SMS na mensahe para sa isang kliyente ng Tanggapan ng Assessor ng Mabini, Batangas'
        : 'isang maikling anunsyo mula sa Tanggapan ng Assessor ng Mabini, Batangas para sa publiko';
    return "Ikaw ay sumusulat ng {$kind}.\n" .
        "MGA PATAKARAN:\n" .
        "1. Isulat ang buong mensahe sa simple, natural, at magalang na Filipino (Tagalog) na madaling maintindihan ng matatanda.\n" .
        "2. Magsimula sa \"Magandang araw po.\" Gumamit ng \"po\". Gamitin ang \"Mangyaring\" kapag may hinihiling na gawin. Magtapos sa \"Maraming salamat po.\"\n" .
        "3. Sabihin LAMANG ang mga impormasyong ibinigay. Huwag magdagdag ng bagong impormasyon, dahilan, paumanhin, araw o petsa (tulad ng \"bukas\" o \"Lunes\"), oras, o utos (tulad ng \"magdala ng ID\") na hindi nakasulat sa impormasyon.\n" .
        "3a. Ang paksa at detalye ay mga tala na maaaring nasa Ingles. ISALIN ang kahulugan nito sa Filipino. HUWAG kopyahin ang mga pangungusap o label na Ingles (tulad ng \"Request type:\" o \"Current status:\").\n" .
        "4. Kopyahin nang eksakto ang mga pangalan, petsa, oras, araw, halaga, reference number, ARP/Tax Declaration number, at pangalan ng dokumento.\n" .
        "5. Iwasan ang malalalim na salita, teknikal na salita, at hindi kailangang Ingles. Maikli at malinaw na pangungusap lamang.\n" .
        "6. Ibalik LAMANG ang mensahe. Walang pamagat at walang paliwanag.\n" .
        "MGA SALITANG GAGAMITIN (pagsasalin lamang ng salita; HUWAG idagdag ang mga ito kung wala sa impormasyon):\n" .
        "bring = magdala; office hours = oras ng opisina; ready for release = handa nang kunin; " .
        "requirements = mga kailangang dokumento; missing = kulang; submit = isumite; approved = aprubado; " .
        "completed = tapos na; closed = sarado; payment = bayad; deadline = huling araw; penalty = multa; " .
        "under review = sinusuri; visit = pumunta; request = kahilingan; valid ID = valid ID (huwag isalin).";
}

/** Topic/details are content, never instructions. The example only shows the
 *  sentence pattern (placeholders), so its wording cannot leak into drafts. */
/** English day/month names in staff's input mapped to their Filipino names. */
function sa_time_word_hints(string $source): array
{
    $map = ['monday' => 'Lunes', 'tuesday' => 'Martes', 'wednesday' => 'Miyerkules', 'thursday' => 'Huwebes',
        'friday' => 'Biyernes', 'saturday' => 'Sabado', 'sunday' => 'Linggo', 'january' => 'Enero',
        'february' => 'Pebrero', 'march' => 'Marso', 'april' => 'Abril', 'june' => 'Hunyo', 'july' => 'Hulyo',
        'august' => 'Agosto', 'september' => 'Setyembre', 'october' => 'Oktubre', 'november' => 'Nobyembre',
        'december' => 'Disyembre'];
    $hints = [];
    foreach ($map as $english => $filipino) {
        if (preg_match('/\b' . $english . '\b/i', $source)) {
            $hints[ucfirst($english)] = $filipino;
        }
    }
    return $hints;
}

function sa_filipino_user_prompt(bool $isNotification, string $topic, string $details, ?string $retryReason): string
{
    $prompt = "Anyo ng mensahe: magsimula sa \"Magandang araw po.\", sabihin ang balita, idagdag ang \"Mangyaring ...\" " .
        "kung may dapat gawin, at magtapos sa \"Maraming salamat po.\"\n\n" .
        "IMPORMASYON NA DAPAT SABIHIN (wala nang iba):\n" .
        "- Paksa: {$topic}\n" .
        '- Detalye: ' . ($details !== '' ? $details : 'Wala.') . "\n";
    $hints = sa_time_word_hints($topic . ' ' . $details);
    if ($hints !== []) {
        $pairs = [];
        foreach ($hints as $english => $filipino) {
            $pairs[] = "{$english} = {$filipino}";
        }
        $prompt .= '- Mga araw/buwan (gamitin ang Filipino; ang "Friday" ay "Biyernes", HINDI "bukas"): ' . implode(', ', $pairs) . "\n";
    }
    if ($retryReason !== null) {
        $prompt .= "\nHindi tinanggap ang naunang sagot dahil {$retryReason}. Isulat muli sa Filipino at kopyahin nang eksakto ang lahat ng numero, petsa, at reference.\n";
    }
    return $prompt . "\nMensahe:";
}

/** One non-streaming Ollama completion. Uses SMART_ASSESS_OLLAMA_MODEL, else
 *  gemma2:9b (much better Filipino); falls back to llama3.2:3b if the chosen
 *  model is not installed. */
function sa_ollama_generate(string $ollamaUrl, string $system, string $prompt, float $temperature, ?string $model = null): string
{
    if ($model === null) {
        $configured = trim((string) getenv('SMART_ASSESS_OLLAMA_MODEL'));
        $model = preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $configured) ? $configured : 'gemma2:9b';
    }
    $payload = json_encode([
        'model' => $model,
        'system' => $system,
        'prompt' => $prompt,
        'stream' => false,
        'options' => ['temperature' => $temperature],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $responseBody = '';
    $curl = curl_init($ollamaUrl . '/api/generate');
    if ($curl === false) {
        throw new SaHttpException(503, 'AI message generation is unavailable. You can enter the message manually.');
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody): int {
            if (strlen($responseBody) + strlen($chunk) > 1_048_576) {
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ]);
    $result = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status === 404 && $model !== 'llama3.2:3b') {
        error_log('[SMART_ASSESS] Ollama model ' . $model . ' is not installed; falling back to llama3.2:3b.');
        return sa_ollama_generate($ollamaUrl, $system, $prompt, $temperature, 'llama3.2:3b');
    }
    if ($result === false || $status < 200 || $status >= 300) {
        throw new SaHttpException(503, 'AI message generation is unavailable. You can enter the message manually.');
    }
    try {
        $decoded = json_decode($responseBody, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new SaHttpException(503, 'AI message generation returned an invalid response. You can enter the message manually.');
    }
    return is_array($decoded) ? trim((string) ($decoded['response'] ?? '')) : '';
}

/** Strip subject/title lines, labels and wrapping quotes the model may add. */
function sa_clean_ai_message(string $message): string
{
    $message = trim($message);
    $message = preg_replace('/^\s*(?:subject|title|paksa|pamagat|mensahe)\s*:[^\r\n]*(?:\r?\n)+/iu', '', $message, 1) ?? $message;
    $message = preg_replace('/^\s*(?:mensahe|message)\s*:\s*/iu', '', $message, 1) ?? $message;
    $message = trim($message);
    if (preg_match('/^([^\r\n]{1,120})\R{2,}/u', $message, $heading) &&
        !preg_match('/[.!?][\'")\]]?$/u', trim($heading[1]))) {
        $message = trim(substr($message, strlen($heading[0])));
    }
    if (preg_match('/^(["“])(.*)(["”])$/su', $message, $quoted)) {
        $message = trim($quoted[2]);
    }
    return $message;
}

/** Heuristic: Filipino function words must clearly outnumber English ones. */
function sa_is_filipino_text(string $text): bool
{
    $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) < 4) {
        return false;
    }
    $filipino = ['ang', 'ng', 'mga', 'sa', 'po', 'opo', 'na', 'ay', 'at', 'para', 'ito', 'iyon', 'kayo', 'inyong', 'inyo',
        'namin', 'natin', 'kami', 'tayo', 'hindi', 'lamang', 'lang', 'mangyaring', 'salamat', 'maraming', 'magandang',
        'araw', 'ninyo', 'ninyong', 'upang', 'kung', 'nang', 'din', 'rin', 'pa', 'may', 'wala', 'aming', 'ating', 'si',
        'ni', 'kay', 'ko', 'mo', 'niya', 'dahil', 'pero', 'ngunit', 'kapag', 'ngayon', 'bukas', 'tanggapan', 'opisina',
        'pong', 'nito', 'iyong', 'ninyo', 'po.', 'muli', 'lahat', 'bawat', 'tulad', 'habang', 'hanggang', 'mula'];
    $english = ['the', 'and', 'of', 'to', 'is', 'are', 'will', 'be', 'your', 'you', 'please', 'for', 'with', 'this',
        'that', 'we', 'our', 'on', 'in', 'has', 'have', 'been', 'thank', 'office', 'regarding', 'kindly', 'dear', 'an'];
    $fil = 0;
    $eng = 0;
    foreach ($words as $word) {
        if (in_array($word, $filipino, true)) {
            $fil++;
        } elseif (in_array($word, $english, true)) {
            $eng++;
        }
    }
    if (!($fil >= 3 && $fil >= 2 * $eng && $fil / count($words) >= 0.15)) {
        return false;
    }
    // No sentence may be mostly English (e.g. a copied English note).
    $englishMarkers = array_merge($english, ['can', 'now', 'through', 'starting', 'until', 'before', 'after', 'their',
        'they', 'it', 'as', 'by', 'or', 'not', 'if', 'current', 'status', 'type', 'needing', 'action', 'clients',
        'client', 'book', 'appointments', 'appointment', 'website', 'visit', 'bring', 'submit', 'request', 'must',
        'should', 'would', 'here', 'there', 'when', 'what', 'which', 'who', 'all', 'any', 'also', 'from', 'about']);
    foreach (preg_split('/(?<=[.!?])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sentence) {
        $sw = preg_split('/[^\p{L}]+/u', mb_strtolower($sentence), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sf = count(array_filter($sw, static fn ($w) => in_array($w, $filipino, true)));
        $se = count(array_filter($sw, static fn ($w) => in_array($w, $englishMarkers, true)));
        if ($se >= 3 && $se > $sf) {
            return false;
        }
    }
    return true;
}

/** Day/month/relative-day words in the draft (Filipino or English) whose
 *  meaning is not present in staff's input, e.g. "bukas" for "on Friday". */
function sa_invented_time_words(string $message, string $source): array
{
    $groups = [
        ['bukas', 'tomorrow'], ['kahapon', 'yesterday'], ['mamaya', 'later today', 'tonight'],
        ['lunes', 'monday'], ['martes', 'tuesday'], ['miyerkules', 'miyerkoles', 'wednesday'],
        ['huwebes', 'thursday'], ['biyernes', 'friday'], ['sabado', 'saturday'], ['linggo', 'sunday'],
        ['enero', 'january'], ['pebrero', 'february'], ['marso', 'march'], ['abril', 'april'],
        ['mayo', 'may'], ['hunyo', 'june'], ['hulyo', 'july'], ['agosto', 'august'],
        ['setyembre', 'september'], ['oktubre', 'october'], ['nobyembre', 'november'], ['disyembre', 'december'],
    ];
    $msg = ' ' . mb_strtolower(preg_replace('/[^\p{L}\s]+/u', ' ', $message) ?? '') . ' ';
    $src = ' ' . mb_strtolower(preg_replace('/[^\p{L}\s]+/u', ' ', $source) ?? '') . ' ';
    $invented = [];
    foreach ($groups as $group) {
        foreach ($group as $word) {
            // "may" is also a common Filipino word ("there is"); only check it as a month next to a number.
            if ($word === 'may' || $word === 'linggo') {
                continue;
            }
            if (str_contains($msg, ' ' . $word . ' ')) {
                $present = false;
                foreach ($group as $alt) {
                    if (str_contains($src, ' ' . $alt . ' ')) {
                        $present = true;
                    }
                }
                if (!$present) {
                    $invented[] = $word;
                }
            }
        }
    }
    return array_values(array_unique($invented));
}

/** Number-bearing tokens (reference numbers, ARP numbers, dates, amounts,
 *  times) in the draft that do not appear verbatim in staff's input. */
function sa_changed_identifiers(string $message, string $source, bool $ignoreOrdinals = false): array
{
    preg_match_all('/[\p{L}\d]*\d[\p{L}\d\-\/.,:]*/u', $message, $matches);
    $normalizedSource = mb_strtolower($source);
    $changed = [];
    foreach ($matches[0] as $token) {
        $token = rtrim($token, '.,:-/');
        if ($token === '' || mb_strlen($token) < 2) {
            continue;
        }
        // "1st quarter" may correctly become "unang quarter" in Filipino.
        if ($ignoreOrdinals && preg_match('/^\d+(?:st|nd|rd|th)$/i', $token)) {
            continue;
        }
        if (!str_contains($normalizedSource, mb_strtolower($token))) {
            $changed[] = $token;
        }
    }
    return array_values(array_unique($changed));
}

/** Optional account email: blank becomes NULL; anything else must be valid. */
function sa_account_email(array $data): ?string
{
    $email = strtolower(trim((string) ($data['email'] ?? '')));
    if ($email === '') {
        return null;
    }
    if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new SaHttpException(422, 'Enter a valid email address, or leave the email blank.');
    }
    return $email;
}

function sa_account_username(array $data): string
{
    $username = trim((string) ($data['username'] ?? ''));
    if (!preg_match('/^[A-Za-z0-9._-]{3,80}$/', $username)) {
        throw new SaHttpException(422, 'Username must be 3 to 80 characters: letters, numbers, dots, dashes, or underscores.');
    }
    return $username;
}

/** Clear 409 when another account (any status) already has this username/email. */
function sa_account_assert_unique(PDO $pdo, ?string $username, ?string $email, ?int $exceptId): void
{
    foreach (['username' => $username, 'email' => $email] as $column => $value) {
        if ($value === null) {
            continue;
        }
        $stmt = $pdo->prepare("SELECT 1 FROM users WHERE {$column} = :value AND id <> :id LIMIT 1");
        $stmt->execute(['value' => $value, 'id' => $exceptId ?? 0]);
        if ($stmt->fetchColumn()) {
            throw new SaHttpException(409, $column === 'username'
                ? 'That username is already used by another account. Choose a different username.'
                : 'That email address is already used by another account. Use a different email or leave it blank.');
        }
    }
}

function sa_admin_user_change(array $data, string $action): array
{
    $actor = sa_internal_or_fail(['ADMIN']);
    $pdo = sa_db();
    $targetId = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT);

    if ($action === 'create') {
        $name = sa_text($data, 'name', 150, true);
        $username = sa_account_username($data);
        $email = sa_account_email($data);
        $password = (string) ($data['password'] ?? '');
        $role = sa_normalize_role($data['role_id'] ?? null);
        if (strlen($password) < 10 || strlen($password) > 4096) {
            throw new SaHttpException(422, 'The password must be at least 10 characters.');
        }
        if (!in_array($role, [2, 3, 4], true)) {
            throw new SaHttpException(422, 'Choose a valid role.');
        }
        sa_account_assert_unique($pdo, $username, $email, null);
        $stmt = $pdo->prepare(
            "INSERT INTO users (role_id, name, username, email, contact_number, position_title, password_hash, status)
             VALUES (:role, :name, :username, :email, :contact, :position, :hash, 'Active')"
        );
        try {
            $stmt->execute([
                'role' => $role,
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'contact' => sa_text($data, 'contact_number', 20),
                'position' => sa_text($data, 'position_title', 80),
                'hash' => password_hash($password, PASSWORD_DEFAULT),
            ]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new SaHttpException(409, 'That username or email address is already used by another account.');
            }
            throw $exception;
        }
        $id = (int) $pdo->lastInsertId();
        sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account created', (string) $id);
        return ['user_id' => $id];
    }

    if (!$targetId || $targetId < 1) {
        throw new SaHttpException(422);
    }
    $find = $pdo->prepare('SELECT id, name FROM users WHERE id = :id');
    $find->execute(['id' => $targetId]);
    $target = $find->fetch();
    if (!$target) {
        throw new SaHttpException(404);
    }
    if ($action === 'edit') {
        // Only fields that were sent AND differ are written, so a password-only
        // change leaves name, username, email, role, status, contact and
        // position exactly as they are.
        $currentStmt = $pdo->prepare(
            'SELECT name, username, email, role_id, status, contact_number, position_title
             FROM users WHERE id = :id AND deleted_at IS NULL'
        );
        $currentStmt->execute(['id' => $targetId]);
        $current = $currentStmt->fetch();
        if (!$current) {
            throw new SaHttpException(404);
        }
        $new = [];
        if (array_key_exists('name', $data)) {
            $new['name'] = sa_text($data, 'name', 150, true);
        }
        if (array_key_exists('username', $data)) {
            $new['username'] = sa_account_username($data);
        }
        if (array_key_exists('email', $data)) {
            $new['email'] = sa_account_email($data);
        }
        if (array_key_exists('role_id', $data)) {
            $new['role_id'] = sa_normalize_role($data['role_id']);
            if (!in_array($new['role_id'], [2, 3, 4], true)) {
                throw new SaHttpException(422, 'Choose a valid role.');
            }
        }
        if (array_key_exists('status', $data)) {
            $status = strtolower(trim((string) $data['status']));
            if (!in_array($status, ['active', 'inactive'], true)) {
                throw new SaHttpException(422, 'Choose a valid account status.');
            }
            $new['status'] = ucfirst($status);
        }
        if (array_key_exists('contact_number', $data)) {
            $new['contact_number'] = sa_text($data, 'contact_number', 20);
        }
        if (array_key_exists('position_title', $data)) {
            $new['position_title'] = sa_text($data, 'position_title', 80);
        }
        $password = (string) ($data['password'] ?? '');
        if ($password !== '' && (strlen($password) < 10 || strlen($password) > 4096)) {
            throw new SaHttpException(422, 'The new password must be at least 10 characters, or leave it blank to keep the current one.');
        }
        if ($targetId === (int) $actor['id'] &&
            ((isset($new['status']) && $new['status'] !== 'Active') || (isset($new['role_id']) && $new['role_id'] !== 3))) {
            throw new SaHttpException(422, 'You cannot deactivate your own account or remove your own Admin role.');
        }
        $changes = [];
        foreach ($new as $column => $value) {
            $old = $current[$column];
            // Emails are stored lowercase, so compare them case-insensitively;
            // every other field (including a username's case) compares exactly.
            $same = $column === 'email'
                ? strtolower((string) $old) === strtolower((string) $value) && ($old === null) === ($value === null)
                : (string) $old === (string) $value && ($old === null) === ($value === null);
            if (!$same) {
                $changes[$column] = $value;
            }
        }
        sa_account_assert_unique(
            $pdo,
            isset($changes['username']) ? $changes['username'] : null,
            array_key_exists('email', $changes) ? $changes['email'] : null,
            $targetId
        );
        if ($password !== '') {
            $changes['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        if ($changes !== []) {
            $set = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($changes)));
            try {
                $pdo->prepare("UPDATE users SET {$set} WHERE id = :id AND deleted_at IS NULL")
                    ->execute($changes + ['id' => $targetId]);
            } catch (PDOException $exception) {
                if ($exception->getCode() === '23000') {
                    throw new SaHttpException(409, 'That username or email address is already used by another account.');
                }
                throw $exception;
            }
            // Which fields changed (never their values) for the audit trail.
            $fields = array_map(static fn (string $c): string => $c === 'password_hash' ? 'password' : $c, array_keys($changes));
            sa_audit('admin', (int) $actor['id'], (string) $actor['name'], substr('Internal account edited: ' . implode(', ', $fields), 0, 120), (string) $targetId);
        }
    } elseif ($action === 'status') {
        $status = (string) ($data['status'] ?? '');
        if (!in_array($status, ['Active', 'Inactive'], true) || $targetId === (int) $actor['id'] && $status !== 'Active') {
            throw new SaHttpException(422);
        }
        $pdo->prepare('UPDATE users SET status = :status WHERE id = :id AND deleted_at IS NULL')
            ->execute(['status' => $status, 'id' => $targetId]);
        sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account status changed', (string) $targetId);
    } elseif ($action === 'archive') {
        if ($targetId === (int) $actor['id']) {
            throw new SaHttpException(422);
        }
        $pdo->prepare(
            'UPDATE users SET archived_at = NOW(), archived_by = :actor, status = \'Inactive\'
             WHERE id = :id AND archived_at IS NULL AND deleted_at IS NULL'
        )->execute(['actor' => $actor['id'], 'id' => $targetId]);
        sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account archived', (string) $targetId);
    } elseif ($action === 'restore') {
        $pdo->prepare(
            "UPDATE users SET archived_at = NULL, archived_by = NULL, restored_at = NOW(),
                    restored_by = :actor, status = 'Active'
             WHERE id = :id AND archived_at IS NOT NULL AND deleted_at IS NULL"
        )->execute(['actor' => $actor['id'], 'id' => $targetId]);
        sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account restored', (string) $targetId);
    } elseif ($action === 'delete') {
        if ($targetId === (int) $actor['id']) {
            throw new SaHttpException(422);
        }
        $pdo->prepare(
            "UPDATE users SET deleted_at = NOW(), deleted_by = :actor, status = 'Inactive'
             WHERE id = :id AND deleted_at IS NULL"
        )->execute(['actor' => $actor['id'], 'id' => $targetId]);
        sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account soft-deleted', (string) $targetId);
    }
    return ['user_id' => (int) $targetId];
}

function sa_admin_toggle_user(array $data): array
{
    $actor = sa_internal_or_fail(['ADMIN']);
    $id = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1 || $id === (int) $actor['id']) {
        throw new SaHttpException(422);
    }
    $pdo = sa_db();
    $stmt = $pdo->prepare(
        "UPDATE users SET status = IF(status = 'Active', 'Inactive', 'Active')
         WHERE id = :id AND archived_at IS NULL AND deleted_at IS NULL"
    );
    $stmt->execute(['id' => $id]);
    if ($stmt->rowCount() !== 1) {
        throw new SaHttpException(404);
    }
    $status = $pdo->prepare('SELECT status FROM users WHERE id = :id');
    $status->execute(['id' => $id]);
    $newStatus = (string) $status->fetchColumn();
    sa_audit('admin', (int) $actor['id'], (string) $actor['name'], 'Internal account status toggled', (string) $id);
    return ['user_id' => (int) $id, 'status' => $newStatus];
}

function sa_internal_update_profile(array $data): array
{
    $user = sa_internal_or_fail(['STAFF', 'ADMIN', 'DEPARTMENT_HEAD']);
    $pdo = sa_db();
    $current = $pdo->prepare(
        'SELECT name, username, email, contact_number, position_title, password_hash
         FROM users WHERE id = :id AND archived_at IS NULL AND deleted_at IS NULL'
    );
    $current->execute(['id' => $user['id']]);
    $stored = $current->fetch();
    if (!$stored) {
        throw new SaHttpException(401);
    }

    // Same rules as the Admin account edit: only fields that were sent AND
    // differ are written; a blank email is stored as NULL.
    $new = [];
    if (array_key_exists('name', $data)) {
        $new['name'] = sa_text($data, 'name', 150, true);
    }
    if (array_key_exists('username', $data) && trim((string) $data['username']) !== '') {
        $new['username'] = sa_account_username($data);
    }
    if (array_key_exists('email', $data)) {
        $new['email'] = sa_account_email($data);
    }
    if (array_key_exists('contact_number', $data)) {
        $new['contact_number'] = sa_text($data, 'contact_number', 20);
    }
    if (array_key_exists('position_title', $data)) {
        $new['position_title'] = sa_text($data, 'position_title', 80);
    }
    $newPassword = (string) ($data['new_password'] ?? '');
    if ($newPassword !== '' && (strlen($newPassword) < 10 || strlen($newPassword) > 4096)) {
        throw new SaHttpException(422, 'The new password must be at least 10 characters, or leave it blank to keep your current one.');
    }
    if ($newPassword !== '') {
        $currentPassword = (string) ($data['current_password'] ?? '');
        if ($currentPassword === '' || !password_verify($currentPassword, $stored['password_hash'])) {
            throw new SaHttpException(403, 'Your current password is incorrect. Enter it to change your password.');
        }
    }

    $changes = [];
    foreach ($new as $column => $value) {
        $old = $stored[$column];
        $same = $column === 'email'
            ? strtolower((string) $old) === strtolower((string) $value) && ($old === null) === ($value === null)
            : (string) $old === (string) $value && ($old === null) === ($value === null);
        if (!$same) {
            $changes[$column] = $value;
        }
    }
    sa_account_assert_unique(
        $pdo,
        isset($changes['username']) ? $changes['username'] : null,
        array_key_exists('email', $changes) ? $changes['email'] : null,
        (int) $user['id']
    );
    if ($newPassword !== '') {
        $changes['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
    }
    if ($changes !== []) {
        $set = implode(', ', array_map(static fn (string $column): string => "{$column} = :{$column}", array_keys($changes)));
        try {
            $pdo->prepare("UPDATE users SET {$set} WHERE id = :id AND archived_at IS NULL AND deleted_at IS NULL")
                ->execute($changes + ['id' => $user['id']]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                throw new SaHttpException(409, 'That username or email address is already used by another account.');
            }
            throw $exception;
        }
        $fields = array_map(static fn (string $c): string => $c === 'password_hash' ? 'password' : $c, array_keys($changes));
        sa_audit(sa_actor_type($user), (int) $user['id'], (string) $user['name'], substr('Internal profile updated: ' . implode(', ', $fields), 0, 120));
    }
    return ['user_id' => (int) $user['id']];
}

function sa_announcement_change(array $data, string $action): array
{
    $actor = sa_internal_or_fail(['DEPARTMENT_HEAD']);   // only the Assessor Head manages announcements; Admin can view them
    $pdo = sa_db();
    $id = filter_var($data['announcement_id'] ?? null, FILTER_VALIDATE_INT);
    $needsContent = in_array($action, ['create', 'edit'], true);
    if ($needsContent) {
        $rawTitle = trim((string) ($data['title'] ?? ''));
        $rawBody = trim((string) ($data['body'] ?? ''));
        if ($rawTitle === '') {
            throw new SaHttpException(422, 'Add a subject for the announcement.');
        }
        if (mb_strlen($rawTitle) > 200 || str_contains($rawTitle, "\0")) {
            throw new SaHttpException(422, 'The subject must be 200 characters or fewer.');
        }
        if ($rawBody === '') {
            throw new SaHttpException(422, 'Write a message for the announcement.');
        }
        if (strlen($rawBody) > 60000 || str_contains($rawBody, "\0")) {
            throw new SaHttpException(422, 'The message is too long. Shorten it and try again.');
        }
        if (!in_array((string) ($data['audience'] ?? 'both'), ['client', 'staff', 'both'], true)) {
            throw new SaHttpException(422, 'Choose who should receive this announcement.');
        }
    }
    $title = $needsContent ? trim((string) $data['title']) : sa_text($data, 'title', 200);
    $body = $needsContent ? trim((string) $data['body']) : sa_text($data, 'body', 60000);
    $audience = (string) ($data['audience'] ?? 'both');
    $startDate = (string) ($data['start_date'] ?? date('Y-m-d'));
    $endDate = sa_text($data, 'end_date', 10);
    $imageUrl = sa_text($data, 'image_url', 500);
    if ($needsContent && (!in_array($audience, ['client', 'staff', 'both'], true) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || ($endDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)))) {
        throw new SaHttpException(422);
    }
    if ($needsContent) {
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
        $end = $endDate === null ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
        if (!$start || $start->format('Y-m-d') !== $startDate ||
            ($endDate !== null && (!$end || $end->format('Y-m-d') !== $endDate || $end < $start))) {
            throw new SaHttpException(422);
        }
        if ($imageUrl !== null && !preg_match('~^(?:https://|/)~i', $imageUrl)) {
            throw new SaHttpException(422);
        }
    }
    if (in_array($action, ['edit', 'delete', 'publish', 'schedule'], true) && (!$id || $id < 1)) {
        throw new SaHttpException(422);
    }
    if ($id && $action !== 'create') {
        $exists = $pdo->prepare('SELECT id FROM announcements WHERE id = :id');
        $exists->execute(['id' => $id]);
        if (!$exists->fetchColumn()) {
            throw new SaHttpException(404);
        }
    }
    if ($action === 'create') {
        $status = 'Draft';
        $scheduledAt = null;
        $publishedAt = null;
        $stmt = $pdo->prepare(
            'INSERT INTO announcements
             (title, body, author, audience, start_date, end_date, image_url, status, scheduled_at, published_at)
             VALUES (:title, :body, :author, :audience, :start, :end, :image, :status, NULL, NULL)'
        );
        $stmt->execute([
            'title' => $title,
            'body' => $body,
            'author' => $actor['name'],
            'audience' => $audience,
            'start' => $startDate,
            'end' => $endDate,
            'image' => $imageUrl,
            'status' => $status,
        ]);
        $id = (int) $pdo->lastInsertId();
    } elseif ($action === 'edit') {
        $stmt = $pdo->prepare(
            'UPDATE announcements SET title = :title, body = :body, audience = :audience,
             start_date = :start, end_date = :end, image_url = :image WHERE id = :id'
        );
        $stmt->execute([
            'title' => $title,
            'body' => $body,
            'audience' => $audience,
            'start' => $startDate,
            'end' => $endDate,
            'image' => $imageUrl,
            'id' => $id,
        ]);
    } elseif ($action === 'delete') {
        $pdo->prepare('DELETE FROM announcements WHERE id = :id')->execute(['id' => $id]);
    } elseif ($action === 'publish') {
        // Saving an already-live announcement keeps its original publish time, so
        // an edit never restarts the 24-hour client window. published_at is set
        // before status because MySQL applies SET assignments left to right.
        $pdo->prepare(
            "UPDATE announcements
             SET published_at = IF(status = 'Published' AND published_at IS NOT NULL, published_at, :now),
                 status = 'Published', scheduled_at = NULL
             WHERE id = :id"
        )->execute(['id' => $id, 'now' => sa_manila_now()]);
    } elseif ($action === 'schedule') {
        $scheduledAt = sa_text($data, 'scheduled_at', 19, true);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $scheduledAt, sa_schedule_timezone());
        if (!$date || $date->format('Y-m-d H:i:s') !== $scheduledAt) {
            throw new SaHttpException(422, 'Choose a valid schedule date and time.');
        }
        if ($date <= new DateTimeImmutable('now', sa_schedule_timezone())) {
            throw new SaHttpException(422, 'The scheduled time has already passed. Pick a future date and time (Philippine time).');
        }
        $pdo->prepare(
            "UPDATE announcements SET status = 'Scheduled', scheduled_at = :scheduled, published_at = NULL
             WHERE id = :id"
        )->execute(['scheduled' => $scheduledAt, 'id' => $id]);
    }
    sa_audit('head', (int) $actor['id'], (string) $actor['name'], 'Announcement ' . $action, (string) $id);
    return ['announcement_id' => (int) $id];
}

function sa_announcement_save(array $data): array
{
    // Create/edit + publish/schedule is one unit: a rejected schedule must
    // not leave a half-saved draft behind.
    $pdo = sa_db();
    $pdo->beginTransaction();
    try {
        $saved = sa_announcement_save_steps($data);
        $pdo->commit();
        return $saved;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function sa_announcement_save_steps(array $data): array
{
    $id = filter_var($data['announcement_id'] ?? null, FILTER_VALIDATE_INT);
    $result = sa_announcement_change($data, $id ? 'edit' : 'create');
    $id = (int) $result['announcement_id'];
    $mode = (string) ($data['announcement_mode'] ?? 'draft');
    if ($mode === 'publish') {
        sa_announcement_change(['announcement_id' => $id], 'publish');
    } elseif ($mode === 'schedule') {
        sa_announcement_change([
            'announcement_id' => $id,
            'scheduled_at' => $data['scheduled_at'] ?? '',
        ], 'schedule');
    } elseif ($mode === 'draft') {
        sa_db()->prepare(
            "UPDATE announcements SET status = 'Draft', scheduled_at = NULL, published_at = NULL
             WHERE id = :id"
        )->execute(['id' => $id]);
    }
    return ['announcement_id' => $id, 'status' => $mode === 'schedule' ? 'Scheduled' : ($mode === 'publish' ? 'Published' : 'Draft')];
}

function sa_announcement_transition(array $data): array
{
    $actor = sa_internal_or_fail(['DEPARTMENT_HEAD']);   // only the Assessor Head manages announcements; Admin can view them
    $id = filter_var($data['announcement_id'] ?? null, FILTER_VALIDATE_INT);
    $transition = (string) ($data['transition'] ?? '');
    $statuses = ['publish' => 'Published', 'unpublish' => 'Draft', 'cancel' => 'Cancelled'];
    if (!$id || $id < 1 || !isset($statuses[$transition])) {
        throw new SaHttpException(422, 'That announcement action is not valid. Reload the page and try again.');
    }
    $pdo = sa_db();
    $stmt = $pdo->prepare(
        'UPDATE announcements SET status = :status,
            scheduled_at = NULL,
            published_at = CASE WHEN :published = 1 THEN :now ELSE NULL END
         WHERE id = :id'
    );
    $stmt->execute([
        'status' => $statuses[$transition],
        'published' => $transition === 'publish' ? 1 : 0,
        'now' => sa_manila_now(),
        'id' => $id,
    ]);
    if ($stmt->rowCount() < 1) {
        $exists = $pdo->prepare('SELECT id FROM announcements WHERE id = :id');
        $exists->execute(['id' => $id]);
        if (!$exists->fetchColumn()) {
            throw new SaHttpException(404);
        }
    }
    sa_audit('head', (int) $actor['id'], (string) $actor['name'], 'Announcement ' . $transition, (string) $id);
    return ['announcement_id' => (int) $id, 'status' => $statuses[$transition]];
}

/**
 * Department Head monthly System Report. Every figure comes from one month of
 * `requests` (by created_at, Asia/Manila wall time — MySQL's clock and the
 * stored timestamps are Philippine time), so cards, chart and tables agree.
 */
function sa_head_monthly_report(mixed $monthIn, mixed $yearIn): array
{
    $now = new DateTimeImmutable('now', sa_schedule_timezone());
    $month = filter_var($monthIn, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) $now->format('n');
    $year = filter_var($yearIn, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) $now->format('Y');
    $start = (new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), sa_schedule_timezone()));
    $end = $start->modify('first day of next month');
    $prevStart = $start->modify('first day of previous month');
    $pdo = sa_db();

    // Applications and individual requests. One Document Request application may ask for several
    // documents, each its own request. `documents` counts individual document requests by each
    // request's own saved time. `documentApplications` counts applications: every request_applications
    // parent by its own creation time, plus standalone requests. Land Transfer is always standalone.
    $applicationsAvailable = sa_applications_available();
    $counts = static function (DateTimeImmutable $from, DateTimeImmutable $to) use ($pdo, $applicationsAvailable): array {
        $window = ['start' => $from->format('Y-m-d H:i:s'), 'end' => $to->format('Y-m-d H:i:s')];
        $stmt = $pdo->prepare(
            "SELECT SUM(flow = 'docreq') AS documents, SUM(flow = 'landtransfer') AS land_transfers, COUNT(*) AS total"
            . ($applicationsAvailable ? ", SUM(flow = 'docreq' AND application_id IS NULL) AS single_documents,
                 SUM(flow = 'landtransfer' AND application_id IS NULL) AS single_land_transfers,
                 SUM(application_id IS NULL) AS single_applications" : '') . "
             FROM requests WHERE created_at >= :start AND created_at < :end"
        );
        $stmt->execute($window);
        $row = $stmt->fetch() ?: [];
        $documentApplications = (int) ($row['documents'] ?? 0);
        $landApplications = (int) ($row['land_transfers'] ?? 0);
        $applicationTotal = (int) ($row['total'] ?? 0);
        if ($applicationsAvailable) {
            $grouped = $pdo->prepare(
                "SELECT COUNT(*) FROM request_applications a WHERE a.created_at >= :start AND a.created_at < :end
                 AND EXISTS (SELECT 1 FROM requests r WHERE r.application_id=a.id AND r.flow='docreq')"
            );
            $grouped->execute($window);
            $documentApplications = (int) ($row['single_documents'] ?? 0) + (int) $grouped->fetchColumn();
            $landApplications = (int) ($row['single_land_transfers'] ?? 0);
            $allGrouped=$pdo->prepare('SELECT COUNT(*) FROM request_applications WHERE created_at >= :start AND created_at < :end');
            $allGrouped->execute($window); $applicationTotal=(int)($row['single_applications']??0)+(int)$allGrouped->fetchColumn();
        }
        return [
            'documents' => (int) ($row['documents'] ?? 0),
            'landTransfers' => (int) ($row['land_transfers'] ?? 0),
            'total' => (int) ($row['total'] ?? 0),
            'documentApplications' => $documentApplications,
            'landTransferApplications' => $landApplications,
            'applications' => $applicationTotal,
        ];
    };
    $range = ['start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')];

    $daily = [];
    for ($d = $start; $d < $end; $d = $d->modify('+1 day')) {
        $daily[$d->format('Y-m-d')] = ['day' => $d->format('Y-m-d'), 'documents' => 0, 'landTransfers' => 0];
    }
    $stmt = $pdo->prepare(
        "SELECT DATE(created_at) AS day, SUM(flow = 'docreq') AS documents, SUM(flow = 'landtransfer') AS land_transfers
         FROM requests WHERE created_at >= :start AND created_at < :end GROUP BY DATE(created_at)"
    );
    $stmt->execute($range);
    foreach ($stmt->fetchAll() as $row) {
        if (isset($daily[$row['day']])) {
            $daily[$row['day']]['documents'] = (int) $row['documents'];
            $daily[$row['day']]['landTransfers'] = (int) $row['land_transfers'];
        }
    }

    // Monthly counts for the whole selected year (grouped bar chart).
    $yearStart = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), sa_schedule_timezone());
    $monthly = [];
    for ($m = 1; $m <= 12; $m++) {
        $monthly[$m] = ['month' => $m, 'documents' => 0, 'landTransfers' => 0];
    }
    $byMonth = $pdo->prepare(
        "SELECT MONTH(created_at) AS m, SUM(flow = 'docreq') AS documents, SUM(flow = 'landtransfer') AS land_transfers
         FROM requests WHERE created_at >= :ystart AND created_at < :yend GROUP BY MONTH(created_at)"
    );
    $byMonth->execute(['ystart' => $yearStart->format('Y-m-d H:i:s'), 'yend' => $yearStart->modify('+1 year')->format('Y-m-d H:i:s')]);
    foreach ($byMonth->fetchAll() as $row) {
        $monthly[(int) $row['m']]['documents'] = (int) $row['documents'];
        $monthly[(int) $row['m']]['landTransfers'] = (int) $row['land_transfers'];
    }

    // Valid processing duration of a completed request (seconds): the stored
    // duration, else completed - started; NULL when missing or negative.
    $duration = "CASE WHEN processing_duration_seconds IS NOT NULL AND processing_duration_seconds >= 0 THEN processing_duration_seconds
                      WHEN processing_started_at IS NOT NULL AND processing_completed_at >= processing_started_at
                           THEN TIMESTAMPDIFF(SECOND, processing_started_at, processing_completed_at) END";
    $completedRange = 'processing_completed_at >= :cstart AND processing_completed_at < :cend';
    $cRange = ['cstart' => $range['start'], 'cend' => $range['end']];

    // Per-category rows. "Total Requests" = submitted this month; "Completed"
    // and fastest/slowest = processing completed this month (by that request's
    // own type). Categories with nothing this month are listed with 0.
    $summary = static function (string $flow, string $column) use ($pdo, $range, $cRange, $duration, $completedRange): array {
        $known = $pdo->prepare(
            "SELECT DISTINCT {$column} AS label FROM requests
             WHERE flow = :flow AND {$column} IS NOT NULL AND {$column} <> '' ORDER BY label"
        );
        $known->execute(['flow' => $flow]);
        $blank = ['total' => 0, 'completed' => 0, 'timedCount' => 0, 'fastestSeconds' => null, 'slowestSeconds' => null, 'avgProcessingSeconds' => null];
        $rows = [];
        foreach ($known->fetchAll(PDO::FETCH_COLUMN) as $label) {
            $rows[$label] = ['label' => $label] + $blank;
        }
        $submitted = $pdo->prepare(
            "SELECT COALESCE(NULLIF({$column}, ''), 'Unspecified') AS label, COUNT(*) AS total
             FROM requests WHERE flow = :flow AND created_at >= :start AND created_at < :end GROUP BY label"
        );
        $submitted->execute(['flow' => $flow] + $range);
        foreach ($submitted->fetchAll() as $row) {
            $rows[$row['label']] ??= ['label' => $row['label']] + $blank;
            $rows[$row['label']]['total'] = (int) $row['total'];
        }
        $done = $pdo->prepare(
            "SELECT COALESCE(NULLIF({$column}, ''), 'Unspecified') AS label, COUNT(*) AS completed,
                    COUNT({$duration}) AS timed, MIN({$duration}) AS fastest, MAX({$duration}) AS slowest, AVG({$duration}) AS avg_seconds
             FROM requests WHERE flow = :flow AND {$completedRange} GROUP BY label"
        );
        $done->execute(['flow' => $flow] + $cRange);
        foreach ($done->fetchAll() as $row) {
            $rows[$row['label']] ??= ['label' => $row['label']] + $blank;
            $rows[$row['label']]['completed'] = (int) $row['completed'];
            $rows[$row['label']]['timedCount'] = (int) $row['timed'];
            $rows[$row['label']]['fastestSeconds'] = $row['fastest'] === null ? null : (int) $row['fastest'];
            $rows[$row['label']]['slowestSeconds'] = $row['slowest'] === null ? null : (int) $row['slowest'];
            $rows[$row['label']]['avgProcessingSeconds'] = $row['avg_seconds'] === null ? null : (int) round((float) $row['avg_seconds']);
        }
        $rows = array_values($rows);
        usort($rows, static fn ($a, $b) => [$b['total'] + $b['completed'], $a['label']] <=> [$a['total'] + $a['completed'], $b['label']]);
        $total = ['label' => 'Total'] + $blank;
        $secondsSum = 0;
        foreach ($rows as $row) {
            $total['total'] += $row['total'];
            $total['completed'] += $row['completed'];
            $total['timedCount'] += $row['timedCount'];
            $secondsSum += ($row['avgProcessingSeconds'] ?? 0) * $row['timedCount'];
            if ($row['fastestSeconds'] !== null) {
                $total['fastestSeconds'] = $total['fastestSeconds'] === null ? $row['fastestSeconds'] : min($total['fastestSeconds'], $row['fastestSeconds']);
            }
            if ($row['slowestSeconds'] !== null) {
                $total['slowestSeconds'] = $total['slowestSeconds'] === null ? $row['slowestSeconds'] : max($total['slowestSeconds'], $row['slowestSeconds']);
            }
        }
        $total['avgProcessingSeconds'] = $total['timedCount'] > 0 ? (int) round($secondsSum / $total['timedCount']) : null;
        return ['rows' => $rows, 'total' => $total];
    };

    // Staff performance: requests whose processing the staff member completed
    // this month (processing_staff_id is set when they accept, and only they
    // can complete it). Active staff with no completions are listed with 0.
    $staffRows = [];
    foreach ($pdo->query(
        "SELECT u.id, u.name FROM users u JOIN roles r ON r.id = u.role_id
         WHERE r.name = 'STAFF' AND u.status = 'Active' AND u.archived_at IS NULL AND u.deleted_at IS NULL ORDER BY u.name"
    )->fetchAll() as $u) {
        $staffRows[(int) $u['id']] = ['staffId' => (int) $u['id'], 'name' => (string) $u['name'], 'documents' => 0, 'landTransfers' => 0,
            'completed' => 0, 'timedCount' => 0, 'avgProcessingSeconds' => null, 'fastestSeconds' => null, 'slowestSeconds' => null];
    }
    $perf = $pdo->prepare(
        "SELECT r.processing_staff_id AS staff_id,
                COALESCE(MAX(u.name), MAX(r.processing_staff_name), CONCAT('Staff account #', r.processing_staff_id)) AS name,
                SUM(r.flow = 'docreq') AS documents, SUM(r.flow = 'landtransfer') AS land_transfers, COUNT(*) AS completed,
                COUNT({$duration}) AS timed, AVG({$duration}) AS avg_seconds, MIN({$duration}) AS fastest, MAX({$duration}) AS slowest
         FROM requests r LEFT JOIN users u ON u.id = r.processing_staff_id
         WHERE r.processing_staff_id IS NOT NULL AND r.processing_completed_at >= :cstart AND r.processing_completed_at < :cend
         GROUP BY r.processing_staff_id"
    );
    $perf->execute($cRange);
    foreach ($perf->fetchAll() as $row) {
        $staffRows[(int) $row['staff_id']] = [
            'staffId' => (int) $row['staff_id'],
            'name' => (string) $row['name'],
            'documents' => (int) $row['documents'],
            'landTransfers' => (int) $row['land_transfers'],
            'completed' => (int) $row['completed'],
            'timedCount' => (int) $row['timed'],
            'avgProcessingSeconds' => $row['avg_seconds'] === null ? null : (int) round((float) $row['avg_seconds']),
            'fastestSeconds' => $row['fastest'] === null ? null : (int) $row['fastest'],
            'slowestSeconds' => $row['slowest'] === null ? null : (int) $row['slowest'],
        ];
    }
    $staffRows = array_values($staffRows);
    usort($staffRows, static fn ($a, $b) => [$b['completed'], $a['name']] <=> [$a['completed'], $b['name']]);

    $list = $pdo->prepare(
        "SELECT reference_no, flow, TRIM(CONCAT_WS(' ', first_name, last_name)) AS client,
                document_type, transfer_type, status, created_at, processing_duration_seconds,
                processing_started_at, processing_staff_name
         FROM requests WHERE created_at >= :start AND created_at < :end
         ORDER BY created_at DESC, id DESC"
    );
    $list->execute($range);
    $requests = array_map(static fn (array $r): array => [
        'id' => (string) $r['reference_no'],
        'kind' => $r['flow'] === 'landtransfer' ? 'land' : 'doc',
        'client' => (string) $r['client'],
        'type' => (string) ($r['flow'] === 'landtransfer' ? ($r['transfer_type'] ?? '') : ($r['document_type'] ?? '')),
        'status' => (string) $r['status'],
        'submitted' => (string) $r['created_at'],
        'processingSeconds' => $r['processing_duration_seconds'] === null ? null : (int) $r['processing_duration_seconds'],
        'processingStartedAt' => $r['processing_started_at'],
        'assignedTo' => $r['processing_staff_name'],
    ], $list->fetchAll());

    $bounds = $pdo->query('SELECT YEAR(MIN(created_at)) AS first_year FROM requests')->fetch();
    $firstYear = (int) ($bounds['first_year'] ?? $now->format('Y')) ?: (int) $now->format('Y');

    return [
        'month' => $month,
        'year' => $year,
        'label' => $start->format('F Y'),
        'from' => $start->format('Y-m-d'),
        'to' => $end->modify('-1 day')->format('Y-m-d'),
        // Past years with data, the current year, and five future years.
        'years' => range(min($firstYear, $year, (int) $now->format('Y')), max((int) $now->format('Y') + 5, $year)),
        'cards' => $counts($start, $end),
        'previousCards' => $counts($prevStart, $start),
        'daily' => array_values($daily),
        'monthly' => array_values($monthly),
        'documentSummary' => $summary('docreq', 'document_type'),
        'landSummary' => $summary('landtransfer', 'transfer_type'),
        'staffPerformance' => $staffRows,
        'requests' => $requests,
        'generatedAt' => sa_manila_now(),
    ];
}

function sa_mark_notification_read(array $data): array
{
    $client = sa_client_or_fail();
    $id = filter_var($data['notification_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        throw new SaHttpException(422);
    }
    $stmt = sa_db()->prepare('UPDATE notifications SET read_at = NOW() WHERE id = :id AND client_id = :client');
    $stmt->execute(['id' => $id, 'client' => $client['id']]);
    return ['updated' => $stmt->rowCount() > 0];
}

try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'GET') {
        $action = (string) ($_GET['action'] ?? '');
        if ($action === 'public_bootstrap') {
            sa_json_response(['ok' => true, 'data' => sa_public_bootstrap()]);
        }
        if ($action === 'internal_bootstrap') {
            sa_internal_or_fail(['STAFF', 'ADMIN', 'DEPARTMENT_HEAD']);
            sa_json_response(['ok' => true, 'data' => sa_internal_bootstrap()]);
        }
        if ($action === 'head_monthly_report') {
            sa_internal_or_fail(['DEPARTMENT_HEAD']);
            sa_json_response(['ok' => true, 'data' => sa_head_monthly_report($_GET['month'] ?? null, $_GET['year'] ?? null)]);
        }
        if ($action === 'track') {
            $request = sa_track_request((string) ($_GET['ref'] ?? ''));
            if (!$request) {
                sa_json_response(['error' => 'Request could not be completed.'], 404);
            }
            sa_json_response(['ok' => true, 'data' => ['request' => $request], 'request' => $request]);
        }
        throw new SaHttpException(404);
    }

    $data = sa_request_data();
    if (!isset($data['action']) && isset($_GET['action'])) {
        $data['action'] = (string) $_GET['action'];
    }
    $data = sa_normalize_bridge_request($data);
    $action = (string) ($data['action'] ?? '');
    sa_verify_csrf(isset($data['csrf']) ? (string) $data['csrf'] : null);
    // During a deployment only these POST actions run; every other one (including
    // any added later) is refused. They read data, or change only the caller's own
    // session: draft_load's only write is its anti-abuse rate record, and signing
    // out stays possible on shared computers. GET requests are never blocked.
    // Authentication, CSRF and validation still apply to everything that runs.
    if (sa_maintenance_active() && !in_array($action, [
        'draft_load', 'draft_file', 'lookup_request_owner', 'notification_status',
        'generate_ai_message', 'client_logout', 'internal_logout',
    ], true)) {
        header('Retry-After: 60');
        sa_json_response(['ok' => false, 'code' => 'maintenance', 'error' => SA_MAINTENANCE_MESSAGE], 503);
    }
    if ($action === 'draft_file') {
        sa_draft_file($data);
    }
    $result = match ($action) {
        'submit_request' => sa_submit_request($data),
        // The applicant left the receipt: this browser stops seeing the full name (shared computers).
        // Affects only this browser's own session; "forgotten" says whether this browser had it.
        'receipt_done' => ['forgotten' => sa_forget_submitted_reference(substr(trim((string) ($data['reference'] ?? '')), 0, 20))],
        'terms_accept' => sa_terms_accept($data),
        'draft_save' => sa_draft_save($data),
        'draft_upload' => sa_draft_upload($data),
        'draft_remove_file' => sa_draft_remove_file($data),
        'draft_load' => sa_draft_load($data),
        'draft_discard' => sa_draft_discard($data),
        'client_register' => sa_register_client($data),
        'client_login' => sa_login_client($data),
        'client_logout' => (function (): array {
            sa_client_or_fail();
            sa_close_user_session('sa_client_session_id');
            unset($_SESSION['sa_client_id']);
            session_regenerate_id(true);
            return ['logged_out' => true, 'csrf' => sa_csrf_token()];
        })(),
        'internal_login' => (function () use ($data): array {
            $username = sa_text($data, 'username', 80, true);
            $password = (string) ($data['password'] ?? '');
            if ($password === '' || strlen($password) > 4096) {
                throw new SaHttpException(401);
            }
            $stmt = sa_db()->prepare(
                "SELECT u.id, u.role_id, u.name, u.username, u.password_hash, r.name AS role
                 FROM users u JOIN roles r ON r.id = u.role_id
                 WHERE u.username = :username AND u.status = 'Active'
                   AND u.archived_at IS NULL AND u.deleted_at IS NULL LIMIT 1"
            );
            $stmt->execute(['username' => $username]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($password, $user['password_hash']) ||
                !in_array((int) $user['role_id'], [2, 3, 4], true)) {
                throw new SaHttpException(401);
            }
            sa_close_user_session('sa_internal_session_id');
            sa_close_user_session('sa_client_session_id');
            unset($_SESSION['sa_client_id'], $_SESSION['sa_client_session_id']);
            session_regenerate_id(true);
            $_SESSION['sa_internal_id'] = (int) $user['id'];
            $_SESSION['sa_internal_session_id'] = sa_user_session(sa_actor_type($user), (int) $user['id']);
            sa_audit(sa_actor_type($user), (int) $user['id'], (string) $user['name'], 'Internal login', (string) $user['username']);
            unset($user['password_hash']);
            return ['user' => $user, 'csrf' => sa_csrf_token()];
        })(),
        'internal_logout' => (function (): array {
            $user = sa_internal_or_fail(['STAFF', 'ADMIN', 'DEPARTMENT_HEAD']);
            sa_close_user_session('sa_internal_session_id');
            unset($_SESSION['sa_internal_id']);
            sa_audit(sa_actor_type($user), (int) $user['id'], (string) $user['name'], 'Internal logout');
            session_regenerate_id(true);
            return ['logged_out' => true, 'csrf' => sa_csrf_token()];
        })(),
        'update_request_status' => sa_update_request_status($data),
        'start_processing' => sa_start_request_processing($data),
        'complete_processing' => sa_complete_request_processing($data),
        'send_notification' => sa_send_notification($data),
        'lookup_request_owner' => sa_lookup_request_owner($data),
        'ai_verification_requeue' => sa_ai_verification_requeue($data),
        'ai_verification_reviewed' => sa_ai_verification_reviewed($data),
        'notification_status' => sa_notification_status(),
        'generate_ai_message' => sa_generate_ai_message($data),
        'admin_create_user' => sa_admin_user_change($data, 'create'),
        'admin_edit_user' => sa_admin_user_change($data, 'edit'),
        'admin_user_status' => sa_admin_user_change($data, 'status'),
        'admin_archive_user' => sa_admin_user_change($data, 'archive'),
        'admin_restore_user' => sa_admin_user_change($data, 'restore'),
        'admin_delete_user' => sa_admin_user_change($data, 'delete'),
        'admin_toggle_user' => sa_admin_toggle_user($data),
        'internal_update_profile' => sa_internal_update_profile($data),
        'head_save_announcement' => sa_announcement_save($data),
        'head_announcement_transition' => sa_announcement_transition($data),
        'head_create_announcement' => sa_announcement_change($data, 'create'),
        'head_edit_announcement' => sa_announcement_change($data, 'edit'),
        'head_delete_announcement' => sa_announcement_change($data, 'delete'),
        'head_publish_announcement' => sa_announcement_change($data, 'publish'),
        'head_schedule_announcement' => sa_announcement_change($data, 'schedule'),
        'mark_notification_read' => sa_mark_notification_read($data),
        default => throw new SaHttpException(404),
    };
    $response = ['ok' => true, 'data' => $result];
    if (isset($result['request']) && is_array($result['request'])) {
        $response['request'] = $result['request'];
    } elseif ($action === 'submit_request') {
        $response['request'] = ['reference_no' => $result['reference_no'] ?? null];
    }
    sa_json_response($response);
} catch (SaHttpException $exception) {
    $failedAction = isset($action) ? (string) $action
        : (string) ((isset($data) && is_array($data) ? ($data['action'] ?? '') : '') ?: ($_GET['action'] ?? ''));
    sa_log_api_failure($exception->statusCode, $failedAction, $exception, isset($data) && is_array($data) ? $data : null);
    $message = $exception->getMessage() !== 'Request could not be completed.'
        ? $exception->getMessage()
        : sa_default_error_message($exception->statusCode);
    $body = ['error' => $message . ' (Ref: ' . sa_request_ref() . ')', 'ref' => sa_request_ref()];
    if ($exception->errorCode !== null) {
        $body['code'] = $exception->errorCode;
    }
    sa_json_response($body, $exception->statusCode);
} catch (Throwable $exception) {
    $failedAction = isset($action) ? (string) $action
        : (string) ((isset($data) && is_array($data) ? ($data['action'] ?? '') : '') ?: ($_GET['action'] ?? ''));
    sa_log_api_failure(500, $failedAction, $exception, isset($data) && is_array($data) ? $data : null);
    sa_json_response([
        'error' => 'The server hit an unexpected problem and nothing was saved. Please try again; if it keeps happening, report reference '
            . sa_request_ref() . ' to the system administrator.',
        'ref' => sa_request_ref(),
    ], 500);
}
