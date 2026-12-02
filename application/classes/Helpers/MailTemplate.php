<?php defined('SYSPATH') or die('No direct script access.');

/**
 * Auto-formats a Mailbox Compose email from a request type, a company and a
 * list of numbers, with the same templates and bulk formats as the custom
 * request form. Formatting only: no request is saved in DRAMS.
 */
class Helpers_MailTemplate
{
    public static $types = array(
        3 => 'Subscriber Against Mobile Number',
        4 => 'Location Against Mobile Number',
        1 => 'CDR Against Mobile Number',
        2 => 'CDR Against IMEI Number',
        5 => "SIM's Against CNIC Number",
    );

    /** Which list the numbers are, by request type. */
    private static $number_keys = array(1 => 'mobiles', 2 => 'imeis', 3 => 'mobiles', 4 => 'mobiles', 5 => 'cnics');

    /**
     * @param array $input request_type, company_name, numbers (text), start_date,
     *                     end_date (Y-m-d), reference_id (0 for a new one)
     * @return array errors, or to / subject / body (HTML) / reference_id / txt_name
     */
    public static function build(array $input)
    {
        $type = (int) Arr::get($input, 'request_type', 0);
        $company = (int) Arr::get($input, 'company_name', 0);
        if (!isset(self::$types[$type]) || !isset(Helpers_BulkRequest::$TELCO_NAMES[$company])) {
            return array('errors' => array('Select a request type and a company.'));
        }

        $post = array('request_type' => $type, 'company_name' => $company);
        $numbers = array_values(array_unique(preg_split('/[\s,;:]+/', (string) Arr::get($input, 'numbers', ''), -1, PREG_SPLIT_NO_EMPTY)));
        $key = self::$number_keys[$type];
        $post[$key] = $numbers;
        foreach (array('start_date', 'end_date') as $field) {
            $date = DateTime::createFromFormat('!Y-m-d', (string) Arr::get($input, $field, ''));
            $post[$field] = $date ? $date->format('m/d/Y') : '';
        }

        $errors = Helpers_BulkRequest::validate($post);
        if (empty($numbers) && empty($errors)) {
            $errors[] = 'Please add at least one number.';
        }
        if ($errors) {
            return array('errors' => $errors);
        }

        $template = Model_Email::get_email_tempalte($type, $company);
        if (empty($template)) {
            return array('errors' => array('There is no email template for this request type and company.'));
        }

        // Taken from the same counter as real requests, so it cannot clash with one
        $reference_id = (int) Arr::get($input, 'reference_id', 0);
        if ($reference_id < 1) {
            $reference_id = (int) Helpers_Utilities::id_generator('reference_id');
        }

        $body = Helpers_BulkRequest::build($post);
        if ($body === NULL) {
            $text = (string) $template['body_txt'];
            if (strpos($text, '<') === FALSE) {
                $text = htmlspecialchars_decode($text);
            }
            $body = Controller_Adminrequest::_apply_template_placeholders($text, $post);
        }

        $subject = htmlspecialchars_decode((string) $template['subject']);
        $list = implode(',', $numbers);
        $subject = str_replace(array('[mobile_number]', '[cnic_number]', '[imei_number]', '[ptcl_number]'), $list, $subject);

        $fill_reference = function ($m) use ($reference_id) {
            return (!empty($m[1]) ? $m[1] : 'ADM-') . $reference_id;
        };
        $subject = preg_replace_callback('/(ADM-|FIR-)?\[case_number\]/', $fill_reference, $subject);
        $body = preg_replace_callback('/(ADM-|FIR-)?\[case_number\]/', $fill_reference, $body);

        // Ufone reads CDR and IMEI requests from a .txt attachment holding only
        // the format string, and its subject must not be altered
        $is_ufone = ($company === Helpers_BulkRequest::COMPANY_UFONE);
        $txt_name = ($is_ufone && ($type === 1 || $type === 2)) ? $reference_id . '.txt' : '';
        if ($txt_name === '') {
            list($subject, $body) = Helpers_Email::ensure_admin_reference_token($subject, $body, $reference_id, !$is_ufone);
        }
        // After the reference line is added, so its line breaks are kept too
        if (!preg_match('/<(br|p|div|table)\b/i', $body)) {
            $body = nl2br($body);
        }

        $email = Helpers_CompanyEmail::get_email($company, $type);

        return array(
            'errors'       => array(),
            'to'           => (string) Arr::get($email, 'email', ''),
            'subject'      => $subject,
            'body'         => $body,
            'reference_id' => $reference_id,
            'txt_name'     => $txt_name,
        );
    }

    /** Writes the formatted body to a temporary plain-text file; returns its path. */
    public static function text_file($html)
    {
        $text = preg_replace('/<(br\s*\/?|\/p|\/div|\/tr)>\s*/i', "\n", (string) $html);
        $text = trim(html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'));
        $path = tempnam(sys_get_temp_dir(), 'mbx');
        file_put_contents($path, str_replace("\xC2\xA0", ' ', $text));
        return $path;
    }
}
