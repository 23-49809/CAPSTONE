<?php
declare(strict_types=1);

/*
 * Gemini engine (GeminiClient, GeminiWorkerClient, GeminiOcr) with a fake
 * transport: no network, no API key, no real documents. Names are made up.
 *
 *   php tests/gemini_engine_test.php
 *
 * Exit code 0 when every check passes, 1 otherwise.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$app = dirname(__DIR__);
require_once $app . '/app/services/GeminiWorkerClient.php';

$results = [];
$check = static function (string $name, bool $passed, mixed $detail = '') use (&$results): void {
    $results[] = [$passed, $name, $passed ? '' : substr(is_string($detail) ? $detail : (string) json_encode($detail), 0, 300)];
};
$errorOf = static function (Closure $action): string {
    try {
        $action();
        return '';
    } catch (Throwable $exception) {
        return $exception->getMessage();
    }
};

$state = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sa-gemini-test-' . bin2hex(random_bytes(6));
mkdir($state, 0700);
$key = 'AIzaFAKEKEYfortests_0123456789';

// The fake API: transcription requests carry inline_data; analysis requests carry a system instruction.
$calls = [];
$transcript = "TAX DECLARATION OF REAL PROPERTY\nTD/ARP No. 14-0030-00613\nOwner: DELA CRUZ, JUAN";
$analysisStatus = 200;
$transport = static function (string $url, array $headers, string $body, int $timeout) use (&$calls, &$transcript, &$analysisStatus): array {
    $request = json_decode($body, true);
    $calls[] = ['url' => $url, 'headers' => $headers, 'request' => $request, 'timeout' => $timeout];
    $reply = static fn (string $text): array => [200, json_encode(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $text]]]]]])];
    if (isset($request['contents'][0]['parts'][0]['inline_data'])) {
        return $transcript instanceof Closure ? $transcript($request) : $reply($transcript);
    }
    if ($analysisStatus !== 200) {
        return [$analysisStatus, '{"error":{}}'];
    }
    if (isset($request['generationConfig']['responseJsonSchema']) && $analysisStatus === 200 && ($GLOBALS['rejectSchema'] ?? false)) {
        return [400, '{"error":{"message":"schema"}}'];
    }
    $keys = [1 => ['taxDeclaration']];   // every job in this test has only this document
    $documents = array_map(static fn (string $k): array => ['key' => $k, 'document_kind' => 'tax_declaration', 'holder_name' => '',
        'holder_name_clear' => false, 'property_number' => '', 'expected_type_match' => 'yes', 'missing_fields' => []],
        array_values(array_unique($keys[1])));
    return $reply(json_encode(['documents' => $documents, 'findings' => [], 'manual_review_recommended' => false]));
};

$slept = [];
$gemini = new GeminiClient($key, 'gemini-3.8-flash', 120, $transport, static function (int $seconds) use (&$slept): void { $slept[] = $seconds; });
$client = GeminiWorkerClient::forClient($gemini, $state, 600);
$job = static fn (array $documents): array => ['version' => 1, 'job_id' => 7, 'declared' => ['flow' => 'docreq', 'is_owner' => true,
    'first_name' => 'Juan', 'last_name' => 'Dela Cruz', 'arp_number' => '14-0030-00613', 'document_type' => '', 'transfer_type' => ''],
    'documents' => $documents];
$doc = static fn (string $docKey, string $mime): array => ['key' => $docKey, 'label' => 'Tax Declaration', 'mime' => $mime, 'content_base64' => base64_encode('fake-bytes')];

// 1. A normal job: Gemini reads the file, the rules run, Gemini answers the analysis.
$result = $client->analyze($job([$doc('taxDeclaration', 'image/png')]));
$validated = null;
try {
    $validated = DocumentAnalysis::validateWorkerResult($result, ['taxDeclaration']);
} catch (Throwable $exception) {
    $check('the result passes the application\'s own validation', false, $exception->getMessage());
}
$check('the result passes the application\'s own validation', $validated !== null);
$check('the document was read (image_ocr) and the model answered', ($validated['documents'][0]['ocr_status'] ?? '') === 'ok'
    && ($validated['documents'][0]['method'] ?? '') === 'image_ocr' && ($validated['model']['status'] ?? '') === 'ok', $validated);
$check('the engine is recorded as the Gemini model', ($result['ocr_engine'] ?? '') === 'gemini-3.8-flash' && ($result['model']['name'] ?? '') === 'gemini-3.8-flash');
$check('two calls: one transcription, one analysis', count($calls) === 2, count($calls));
$check('the API key travels in a header, never in the URL', !str_contains($calls[0]['url'], $key)
    && in_array('x-goog-api-key: ' . $key, $calls[0]['headers'], true));
$check('the analysis asks for JSON with the schema', ($calls[1]['request']['generationConfig']['responseMimeType'] ?? '') === 'application/json'
    && is_array($calls[1]['request']['generationConfig']['responseJsonSchema'] ?? null));
$check('the job folder is removed afterwards', glob($state . DIRECTORY_SEPARATOR . 'job-*') === []);

// 2. A PDF is sent as a PDF and reported as rasterized.
$calls = [];
$result = $client->analyze($job([$doc('taxDeclaration', 'application/pdf')]));
$check('a PDF is sent with its own MIME type and recorded as rasterized_ocr',
    ($calls[0]['request']['contents'][0]['parts'][0]['inline_data']['mime_type'] ?? '') === 'application/pdf'
    && ($result['documents'][0]['method'] ?? '') === 'rasterized_ocr');

// 3. Nothing readable: the file is reported as not read; no exception.
$transcript = '[NO TEXT]';
$result = $client->analyze($job([$doc('taxDeclaration', 'image/png')]));
$check('[NO TEXT] is reported as not read (no_text_found)', ($result['documents'][0]['ocr_status'] ?? '') === 'failed'
    && ($result['documents'][0]['ocr_error'] ?? '') === 'no_text_found', $result['documents'][0] ?? null);
$transcript = "TAX DECLARATION OF REAL PROPERTY\nOwner: DELA CRUZ, JUAN";

// 4. Gemini unavailable or over quota while reading: the job is retried later, not marked unreadable.
$transcript = static fn (): array => [429, '{"error":{}}'];
$calls = [];
$slept = [];
$check('a 429 while reading becomes worker_unavailable (an outage: retried later without using an attempt)',
    $errorOf(static fn () => $client->analyze($job([$doc('taxDeclaration', 'image/png')]))) === 'worker_unavailable');
$check('a 429 is retried twice after 5 and 15 s before giving up', count($calls) === 3 && $slept === [5, 15], [count($calls), $slept]);
$tries = 0;
$transcript = static function () use (&$tries): array {
    return ++$tries === 1 ? [503, '{"error":{"message":"high demand"}}']
        : [200, json_encode(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'TAX DECLARATION OF REAL PROPERTY']]]]]])];
};
$check('a brief 503 spike is ridden out by the retry', ($client->analyze($job([$doc('taxDeclaration', 'image/png')]))['documents'][0]['ocr_status'] ?? '') === 'ok');
$transcript = static fn (): array => throw new RuntimeException('ollama_timeout');
$check('a timeout while reading becomes model_timeout',
    $errorOf(static fn () => $client->analyze($job([$doc('taxDeclaration', 'image/png')]))) === 'model_timeout');
$transcript = "TAX DECLARATION OF REAL PROPERTY\nOwner: DELA CRUZ, JUAN";

// 5. Gemini unavailable for the analysis.
$analysisStatus = 503;
$check('a lasting 503 on the analysis becomes worker_unavailable',
    $errorOf(static fn () => $client->analyze($job([$doc('taxDeclaration', 'image/png')]))) === 'worker_unavailable');
$analysisStatus = 200;

// 6. The API refuses the schema: one retry with the schema in the prompt.
$GLOBALS['rejectSchema'] = true;
$calls = [];
$result = $client->analyze($job([$doc('taxDeclaration', 'image/png')]));
$last = end($calls)['request'];
$check('a rejected schema is retried without responseJsonSchema, schema in the prompt',
    ($result['model']['status'] ?? '') === 'ok' && !isset($last['generationConfig']['responseJsonSchema'])
    && str_contains((string) $last['contents'][0]['parts'][0]['text'], 'JSON Schema'), $result['model'] ?? null);
$GLOBALS['rejectSchema'] = false;

// 6a. RECITATION (refused verbatim copy): asked again for the key lines only; refused twice = not read.
$recite = static fn (): array => [200, json_encode(['candidates' => [['finishReason' => 'RECITATION', 'content' => ['parts' => []]]]])];
$transcript = static fn (array $request): array => str_contains($request['contents'][0]['parts'][1]['text'], 'copy only these printed lines')
    ? [200, json_encode(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => "TAX DECLARATION OF REAL PROPERTY\nTD/ARP No. 14-0030-00613"]]]]]])]
    : $recite();
$result = $client->analyze($job([$doc('taxDeclaration', 'image/png')]));
$check('a RECITATION refusal is retried with the key-lines prompt and the document is read',
    ($result['documents'][0]['ocr_status'] ?? '') === 'ok' && ($result['model']['status'] ?? '') === 'ok', $result['documents'][0] ?? null);
$transcript = static fn (): array => $recite();
$result = $client->analyze($job([$doc('taxDeclaration', 'image/png')]));
$check('refused both ways: the document is reported as not read and the job still completes (no endless retry)',
    ($result['documents'][0]['ocr_status'] ?? '') === 'failed', $result['documents'][0] ?? null);
$transcript = "TAX DECLARATION OF REAL PROPERTY\nOwner: DELA CRUZ, JUAN";

// 6a2. No title in the first reading: one more key-lines reading, and the rules see both.
$transcript = static fn (array $request): array => [200, json_encode(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' =>
    str_contains($request['contents'][0]['parts'][1]['text'], 'copy only these printed lines')
        ? "CERTIFICATION\nNO IMPROVEMENT" : "TO WHOM IT MAY CONCERN:\nThis is to certify that the property has no improvement."]]]]]])];
$calls = [];
$result = $client->analyze($job([$doc('certNoImprovement', 'image/png')]));
$check('a first reading without a title gets a key-lines reading, and the title is then found',
    in_array('certification_no_improvement', $result['documents'][0]['kind_evidence'] ?? [], true)
    && count(array_filter($calls, static fn (array $c): bool => isset($c['request']['contents'][0]['parts'][0]['inline_data']))) === 2,
    $result['documents'][0] ?? null);
$transcript = "TAX DECLARATION OF REAL PROPERTY\nOwner: DELA CRUZ, JUAN";

// 6b. A model without "thinking" (Flash Lite) refuses thinkingConfig: retried without it, once per client.
$liteCalls = [];
$lite = GeminiWorkerClient::forClient(new GeminiClient($key, 'gemini-3.5-flash-lite', 120,
    static function (string $url, array $headers, string $body, int $timeout) use (&$liteCalls, $transport): array {
        $liteCalls[] = str_contains($body, 'thinkingConfig');
        return str_contains($body, 'thinkingConfig') ? [400, '{"error":{"message":"Request contains an invalid argument."}}']
            : $transport($url, $headers, $body, $timeout);
    }, static function (int $s): void {}), $state, 600);
$result = $lite->analyze($job([$doc('taxDeclaration', 'image/png')]));
$check('thinkingConfig refused: the document is read and analysed without it, and it is not sent again',
    ($result['model']['status'] ?? '') === 'ok' && ($result['documents'][0]['ocr_status'] ?? '') === 'ok' && $liteCalls === [true, false, false], $liteCalls);

// 6c. Gemini's Markdown and " | " joins are removed so the heading rules still match.
$check('a bold heading split over two lines is a Certification of No Improvement',
    in_array('certification_no_improvement', DocumentAnalysis::kindEvidence(GeminiOcr::plain("**CERTIFICATION**\n**NO IMPROVEMENT**\nTO WHOM IT MAY CONCERN:")), true));
$check('a title joined to a table cell with " | " is a Tax Declaration',
    in_array('tax_declaration', DocumentAnalysis::kindEvidence(GeminiOcr::plain("TAX DECLARATION OF REAL PROPERTY | MUNICIPAL COPY\nTD/ARP No. 14-0030-00613")), true));
$check('a Markdown heading mark and bullets are removed', GeminiOcr::plain("# VICINITY MAP\n- OWNER: X") === "VICINITY MAP\nOWNER: X");

$check('Mabini\'s "Certificate of Non-Delinquency" heading is a Tax Clearance (with or without the hyphen; a mention inside a sentence is not)',
    in_array('tax_clearance', DocumentAnalysis::kindEvidence("Office of the Municipal Treasurer\nCERTIFICATE OF NON - DELINQUENCY\nThis is to certify"), true)
    && in_array('tax_clearance', DocumentAnalysis::kindEvidence("Certification of Non-Delinquency"), true)
    && !in_array('tax_clearance', DocumentAnalysis::kindEvidence("Attach a certificate of non-delinquency issued by the Treasurer for this application."), true));

$check('the Filipino heading "Pagmamana at Pagbabahaging Labas sa Hukuman" is an Extrajudicial Settlement (heading only, not a mention)',
    in_array('extrajudicial_settlement', DocumentAnalysis::kindEvidence("PAGMAMANA AT PAGBABAHAGING LABAS SA HUKUMAN NA MAY\nBILIHAN AT PAGPAPAUBAYA NG KABAHAGI\nALAMIN NG LAHAT:"), true)
    && in_array('extrajudicial_settlement', DocumentAnalysis::kindEvidence("Kasulatan ng Pagmamana at Paghahati Labas sa Hukuman"), true)
    && !in_array('extrajudicial_settlement', DocumentAnalysis::kindEvidence("Ayon sa pagmamana at pagbabahaging labas sa hukuman na nilagdaan noong 2020."), true));

// 6d. Deed heading vs transfer type.
$deed = static fn (array $kinds): array => ['documents' => [['key' => 'notarialDeed', 'kind_evidence' => $kinds]]];
$flag = DocumentAnalysis::deedTypeFindings('Sale', $deed(['deed_of_donation', 'other_deed']));
$check('a Sale with a deed headed Deed of Donation is flagged as a possible inconsistency',
    count($flag) === 1 && $flag[0]['category'] === 'possible_inconsistency' && $flag[0]['document_keys'] === ['notarialDeed'], $flag);
$check('matching deeds and unknown types are not flagged',
    DocumentAnalysis::deedTypeFindings('Sale', $deed(['deed_of_sale'])) === []
    && DocumentAnalysis::deedTypeFindings('Donation', $deed(['deed_of_donation'])) === []
    && DocumentAnalysis::deedTypeFindings('Sale', $deed([])) === []
    && DocumentAnalysis::deedTypeFindings('Inheritance', $deed(['deed_of_sale'])) === []);
$check('a Donation with a deed headed Deed of Sale is flagged', count(DocumentAnalysis::deedTypeFindings('Donation', $deed(['deed_of_sale']))) === 1);

$narrowed = DocumentAnalysis::narrowDeedKinds(['documents' => [['key' => 'notarialDeed', 'accepted_kinds' => ['deed_of_sale', 'deed_of_donation']],
    ['key' => 'vicinityMap', 'accepted_kinds' => ['vicinity_map']]]], 'Sale');
$check('for a Sale, the deed upload accepts only a Deed of Sale (so a Deed of Donation shows as a mismatch on its card)',
    $narrowed['documents'][0]['accepted_kinds'] === ['deed_of_sale'] && $narrowed['documents'][1]['accepted_kinds'] === ['vicinity_map'], $narrowed);
$check('other transfer types keep both deeds', DocumentAnalysis::narrowDeedKinds(['documents' => [['key' => 'notarialDeed',
    'accepted_kinds' => ['deed_of_sale', 'deed_of_donation']]]], 'Inheritance')['documents'][0]['accepted_kinds'] === ['deed_of_sale', 'deed_of_donation']);

// 6e. Validity (office rules: Tax Clearance current year; No Improvement and CTC 6 months). Today = 2026-11-30.
$today = '2026-11-30';
$labelsV = ['taxClearance' => 'Tax Clearance', 'certNoImprovement' => 'Certification of No Improvement', 'ctcTdOrTitle' => 'Certified True Copy of Tax Declaration or Title'];
$v = static fn (string $key, string $text, string $read = 'good'): array => DocumentAnalysis::validityFindings([$key => ['text' => $text, 'readability' => $read]], $labelsV, $today);
$check('dates: written dates are read (word, ordinal, numeric, ISO)',
    DocumentAnalysis::validDates("issued this 20th day of October, 2026\nApril 13, 2026\nDate Paid 10-28-2026\n2026-05-13\n13/04/2026")
    === ['2026-05-13', '2026-10-28', '2026-04-13', '2026-10-20'], DocumentAnalysis::validDates("issued this 20th day of October, 2026\nApril 13, 2026\nDate Paid 10-28-2026\n2026-05-13\n13/04/2026"));
$check('Tax Clearance from this year: nothing; from last year: may no longer be valid',
    $v('taxClearance', 'REAL PROPERTY TAX CLEARANCE issued this 13th day of April, 2026') === []
    && array_column($v('taxClearance', 'REAL PROPERTY TAX CLEARANCE issued this 13th day of April, 2025'), 'category') === ['possible_inconsistency']);
$check('No Improvement issued 41 days ago: nothing; issued 7 months ago: may no longer be valid',
    $v('certNoImprovement', 'CERTIFICATION NO IMPROVEMENT Issued this 20th day of October, 2026') === []
    && array_column($v('certNoImprovement', 'CERTIFICATION NO IMPROVEMENT Issued this 20th day of April, 2026'), 'field') === ['date']);
$check('CTC: the latest date (the certification) counts, not an older approval date',
    $v('ctcTdOrTitle', "TAX DECLARATION APPROVED 2025-01-10\nCERTIFIED TRUE COPY DATE: 10-28-2026") === []);
$check('no readable date: cannot verify (Staff check the original); a future date is not an issue date',
    array_column($v('certNoImprovement', 'CERTIFICATION NO IMPROVEMENT'), 'category') === ['cannot_verify']
    && array_column($v('certNoImprovement', 'CERTIFICATION valid until December 1, 2027'), 'category') === ['cannot_verify']);
$check('poorly read text is not judged', $v('taxClearance', 'TAX CLEARANCE 2020-01-01', 'partial') === []);
$check('the analysis test fixture (CTC dated today, ARP matches) still raises nothing',
    DocumentAnalysis::ruleFindings(['ctcTdOrTitle' => ['text' => str_repeat('TAX DECLARATION OF REAL PROPERTY ', 5) . 'ARP No. 018-00045 Owner JUAN DELA CRUZ Certified true copy ' . date('F j, Y'), 'readability' => 'good']],
        ['last_name' => 'Dela Cruz', 'is_owner' => true, 'arp_number' => '018-00045'], $labelsV) === []);

// 7. Settings.
$check('a malformed API key is refused', $errorOf(static fn () => new GeminiClient('short')) !== ''
    && $errorOf(static fn () => new GeminiClient('AIza with spaces 0123456789')) !== '');
$check('a newer "AQ." key of several hundred characters is accepted',
    $errorOf(static fn () => new GeminiClient('AQ.' . str_repeat('Ab1_-', 180), 'gemini-3.8-flash', 120, $transport)) === '');
$check('a missing key file is refused', $errorOf(static fn () => GeminiClient::fromKeyFile($state . '/none.txt')) !== '');
$check('the lease covers the job time plus the margin', $client->leaseSeconds() === 600 + AiWorkerClient::LEASE_MARGIN_SECONDS);
$check('health is ready once built', $client->health() === AiWorkerClient::HEALTH_READY);

@rmdir($state);
$failed = 0;
foreach ($results as [$passed, $name, $detail]) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' ? ' -- ' . $detail : '') . "\n";
    $failed += $passed ? 0 : 1;
}
echo $failed === 0 ? "\nAll " . count($results) . " checks passed.\n" : "\n{$failed} of " . count($results) . " checks failed.\n";
exit($failed === 0 ? 0 : 1);
