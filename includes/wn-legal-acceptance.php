<?php
/** WebNexus checkout legal acceptance evidence — 2026-10-22. */
if (!defined('WN_TERMS_VERSION')) define('WN_TERMS_VERSION', '1.1.0');
if (!defined('WN_PRIVACY_VERSION')) define('WN_PRIVACY_VERSION', '1.1.0');
function wn_legal_record(PDO $pdo, int $orderId, int $userId, string $channel): void {
    $stmt=$pdo->prepare('INSERT INTO wn_order_legal_acceptances (order_id,user_id,checkout_channel,terms_version,terms_url,privacy_version,privacy_url,accepted_terms,privacy_notice_acknowledged,accepted_at) VALUES (?,?,?,?,?,?,?,1,1,UTC_TIMESTAMP())');
    $stmt->execute([$orderId,$userId,$channel,WN_TERMS_VERSION,'https://webnexus.gr/terms-of-use/',WN_PRIVACY_VERSION,'https://webnexus.gr/privacy-policy/']);
}
