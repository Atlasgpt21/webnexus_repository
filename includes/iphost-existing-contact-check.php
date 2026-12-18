<?php
declare(strict_types=1);

/** Candidate comparison only. Never binds an ID or authorizes registrar writes. */
final class WnIphostExistingContactCheck
{
    public static function compare(string $requestedId,array $response,array $customer,?array $draft=null): array
    {
        $deny=static fn(string $reason): array => ['status'=>'HOLD','reason'=>$reason,'rows'=>[],
            'summary'=>['same'=>0,'different'=>0,'review'=>0],'binding_saved'=>false,'registration_authorised'=>false];
        if (!preg_match('/^[1-9][0-9]{0,17}$/D',$requestedId)) return $deny('invalid_contact_id');
        if (($response['success']??null)!==true) return $deny('provider_success_not_confirmed');
        $contact=$response['contact']??null;
        if (!is_array($contact) || array_is_list($contact)) return $deny('unrecognised_contact_container');
        if (array_key_exists('id',$contact) &&
            (!is_int($contact['id']) && !is_string($contact['id']) || (string)$contact['id']!==$requestedId)) {
            return $deny('provider_contact_identity_mismatch');
        }
        $normalize=static function(string $value): string {
            return trim((string)preg_replace('/\s+/u',' ',$value));
        };
        $result=$deny('comparison_only_not_identity_certification');
        $add=static function(string $field,string $state)use(&$result):void {
            $result['rows'][]=['field'=>$field,'state'=>$state];
            $result['summary'][$state]++;
        };
        $add('response_contact_id',array_key_exists('id',$contact)?'same':'review');
        $type=$customer['customer_type']??null;
        $business=$type==='business';
        $person=$type==='individual';
        $remoteType=$contact['type']??null;
        $add('contact_type',(!$business && !$person) || (!is_string($remoteType) && !is_int($remoteType))
            ?'review':((string)$remoteType===($business?'2':'1')?'same':'different'));
        $pairs=[
            // The manual form verifies POST name, not GET fullname semantics for companies.
            'fullname'=>[$business?null:($customer['name']??null),true],
            'email'=>[$customer['email']??null,false],
            'address'=>[is_string($customer['billing_address']??null) && is_string($customer['billing_number']??null)
                ?trim($customer['billing_address'].' '.$customer['billing_number']):null,false],
            'city'=>[$customer['billing_city']??null,false],
            'postcode'=>[$customer['billing_postcode']??null,false],
        ];
        if ($business) {
            $pairs['organization']=[$customer['ip_trade_name']??null,true];
            $pairs['tax_id']=[$customer['tax_id']??null,false];
        }
        foreach ($pairs as $field=>[$local,$name]) {
            $remote=$contact[$field]??null;
            if (!is_string($local) || !is_string($remote) || !preg_match('//u',$local) ||
                !preg_match('//u',$remote) || $normalize($local)==='' || $normalize($remote)==='') {
                $add($field,'review'); continue;
            }
            $a=$normalize($local); $b=$normalize($remote);
            if ($name) {
                if (!function_exists('mb_strtoupper')) { $add($field,'review'); continue; }
                $a=mb_strtoupper($a,'UTF-8'); $b=mb_strtoupper($b,'UTF-8');
            }
            $add($field,$a===$b?'same':'different');
        }
        // These require full provider-contract and order-snapshot validation, not just profile equality.
        foreach (['country','phones','order_registrant_snapshot','contact_role_authorisation'] as $field) $add($field,'review');
        $result['diagnostics']=self::diagnostics($contact,$customer,$draft);
        return $result;
    }

    private static function diagnostics(array $contact,array $customer,?array $draft): array
    {
        $text=static function(mixed $value): ?string {
            if (!is_string($value) || !preg_match('//u',$value)) return null;
            $value=trim((string)preg_replace('/\s+/u',' ',$value));
            if ($value==='' || !function_exists('mb_strtoupper')) return null;
            return mb_strtoupper($value,'UTF-8');
        };
        $remote=$text($contact['fullname']??null);
        $business=($customer['customer_type']??null)==='business';
        $local=$business?null:$text($customer['name']??null);
        $classify=static function(?string $a,?string $b): string {
            if ($a===null || $b===null) return 'unavailable_or_blank';
            if ($a===$b) return 'same_case_whitespace';
            $left=explode(' ',$a); $right=explode(' ',$b);
            sort($left,SORT_STRING); sort($right,SORT_STRING);
            return $left===$right?'same_words_different_order_review':'different_text_review';
        };
        $draftName=null;
        if (!$business && $draft!==null && is_string($draft['name']??null) && is_string($draft['surname']??null)) {
            $draftName=$text($draft['name'].' '.$draft['surname']);
        }
        $presence=static function(array $source,string $key): string {
            if (!array_key_exists($key,$source)) return 'field_absent';
            if ($source[$key]===null) return 'field_null';
            if (!is_string($source[$key]) && !is_int($source[$key])) return 'unsupported_value_type';
            return trim((string)$source[$key])===''?'field_blank':'value_present_not_certified';
        };
        return [
            'fullname_vs_customer360'=>$classify($remote,$local),
            'fullname_vs_saved_contact_draft'=>$classify($remote,$draftName),
            'customer360_vs_saved_contact_draft'=>$classify($local,$draftName),
            'saved_draft'=>$draft===null?'not_available':'available_not_proof_of_creation',
            'provider_type'=>$presence($contact,'type'),
            'provider_tax_id'=>$presence($contact,'tax_id'),
            'customer_tax_id'=>$presence($customer,'tax_id'),
        ];
    }
}
