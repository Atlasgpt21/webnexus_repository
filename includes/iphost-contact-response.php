<?php
declare(strict_types=1);
/** Pure parser: never performs HTTP, SQL or provider writes. */
function wn_iphost_contact_parse_response(int $httpStatus, string $body): array {
    $result = ['state'=>'verification_pending','contact_id'=>null,'reason'=>'unknown_response','http_status'=>$httpStatus];
    if ($httpStatus < 200 || $httpStatus >= 300) {
        $result['reason'] = 'http_error';
        return $result;
    }
    if (trim($body) === '') {
        $result['reason'] = 'empty_body';
        return $result;
    }
    try {
        $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        $result['reason'] = 'invalid_json';
        return $result;
    }
    if (!is_array($json) || !array_key_exists('success', $json) || !is_bool($json['success'])) {
        $result['reason'] = 'unknown_schema';
        return $result;
    }
    if ($json['success'] === false) {
        $result['state'] = 'provider_rejected';
        $result['reason'] = 'success_false';
        return $result;
    }
    $id = $json['contact_id'] ?? null;
    if ((is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/D', $id))) {
        $result['state'] = 'provider_id_received_unverified';
        $result['contact_id'] = (string)$id;
        $result['reason'] = 'contact_id_received_requires_reconciliation';
        return $result;
    }
    $result['reason'] = 'success_without_valid_contact_id';
    return $result;
}
