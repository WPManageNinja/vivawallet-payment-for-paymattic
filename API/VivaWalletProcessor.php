<?php

namespace VivaWalletPaymentForPaymattic\API;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

use WPPayForm\Framework\Support\Arr;
use WPPayForm\App\Models\Transaction;
use WPPayForm\App\Models\Form;
use WPPayForm\App\Models\Submission;
use WPPayForm\App\Models\OrderItem;
use WPPayForm\App\Services\CountryNames;
use WPPayForm\App\Services\PlaceholderParser;
use WPPayForm\App\Services\ConfirmationHelper;
use WPPayForm\App\Models\SubmissionActivity;

// can't use namespace as these files are not accessible yet
require_once VIVAWALLET_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/VivaWalletElement.php';
require_once VIVAWALLET_PAYMENT_FOR_PAYMATTIC_DIR . '/Settings/VivaWalletSettings.php';
require_once VIVAWALLET_PAYMENT_FOR_PAYMATTIC_DIR . '/API/API.php';


class VivaWalletProcessor
{
    const SETTLED_STATUSES = ['paid', 'refunded', 'partially-refunded'];

    // Pre-authorization, card refund, void, claim refund and installment refund. Viva can report these with status F.
    const NON_PAYMENT_TYPES = [1, 4, 7, 13, 18];

    public $method = 'vivawallet';

    protected $form;

    public function init()
    {
        new  \VivaWalletPaymentForPaymattic\Settings\VivaWalletElement();
        (new  \VivaWalletPaymentForPaymattic\Settings\VivaWalletSettings())->init();

        add_filter('wppayform/choose_payment_method_for_submission', array($this, 'choosePaymentMethod'), 10, 4);
        add_action('wppayform/form_submission_make_payment_' . $this->method, array($this, 'makeFormPayment'), 10, 6);
        add_action('wppayform_payment_frameless_' . $this->method, array($this, 'handleSessionRedirectBack'));
        add_filter('wppayform/entry_transactions_' . $this->method, array($this, 'addTransactionUrl'), 10, 2);
        // add_action('wppayform_ipn_vivawallet_action_refunded', array($this, 'handleRefund'), 10, 3);
        add_filter('wppayform/submitted_payment_items_' . $this->method, array($this, 'validateSubscription'), 10, 4);

        (new \VivaWalletPaymentForPaymattic\API\API())->init();
    }

    protected function getPaymentMode($formId = false)
    {
        $isLive = (new \VivaWalletPaymentForPaymattic\Settings\VivaWalletSettings())->isLive($formId);

        if ($isLive) {
            return 'live';
        }
        return 'test';
    }

    public function addTransactionUrl($transactions, $submissionId)
    {
        foreach ($transactions as $transaction) {
            if ($transaction->payment_method == 'vivawallet' && $transaction->charge_id) {
                $transactionUrl = Arr::get(unserialize($transaction->payment_note), '_links.dashboard.href');
                $transaction->transaction_url =  $transactionUrl;
            }
        }
        return $transactions;
    }

    public function choosePaymentMethod($paymentMethod, $elements, $formId, $form_data)
    {
        if ($paymentMethod) {
            // Already someone choose that it's their payment method
            return $paymentMethod;
        }
        // Now We have to analyze the elements and return our payment method
        foreach ($elements as $element) {
            if ((isset($element['type']) && $element['type'] == 'vivawallet_gateway_element')) {
                return 'vivawallet';
            }
        }
        return $paymentMethod;
    }

    public function makeFormPayment($transactionId, $submissionId, $form_data, $form, $hasSubscriptions, $totalPayable = 0)
    {      
        $paymentMode = $this->getPaymentMode();
       
        $transactionModel = new Transaction();
        if ($transactionId) {
            $transactionModel->updateTransaction($transactionId, array(
                'payment_mode' => $paymentMode
            ));
        }
        $transaction = $transactionModel->getTransaction($transactionId);

        $submission = (new Submission())->getSubmission($submissionId);
        $formDataFormatted = maybe_unserialize($submission->form_data_formatted);
        $this->handleRedirect($transaction, $submission, $form, $form_data, $formDataFormatted, $paymentMode, $hasSubscriptions);
    }

    public function handleRedirect($transaction, $submission, $form, $form_data, $formDataFormatted, $paymentMode, $hasSubscriptions)
    {
        // Get accessToken
        $response = (new API())->makeApiCall('connect/token', [], $form->ID, 'POST', true, '');

        if (!isset($response['access_token'])) {
            wp_send_json_error([
                'message' => $response['error'],
                'payment_error' => true
            ], 423);
        } 

        $accessToken = $response['access_token'];
        $sourceCode = (new \VivaWalletPaymentForPaymattic\Settings\VivaWalletSettings())->getApiKeys($submission->form_id)['source_code'];

        if (!$sourceCode) {
            wp_send_json_error([
                'message' => __('Source code is not set for this form', 'vivawallet-payment-for-paymattic'),
                'payment_error' => true
            ], 423);
        }

        $requireBillingAddress = Arr::get($form_data, '__payment_require_billing_address') == 'yes';
        $paymentMode = $this->getPaymentMode($submission->form_id);
        $address = '';
        $language = 'en-GB';

        if ($requireBillingAddress) {
            if (empty($formDataFormatted['address_input'])) {
                return [
                    'response' => array(
                        'success' => 'false',
                        'error' => __('Billing Address is required.', 'wp-payment-form-pro')
                    )
                ];
            }
            $address = explode(',', $formDataFormatted['address_input']);
        }

        $hasAddress = isset($formDataFormatted['address_input']);

        if ($hasAddress && !$address) {
            $address = explode(',', $formDataFormatted['address_input']);
        }

        $country = 'GB';
        if (isset($address[5]) && !empty($address[5])) {
            $country = CountryNames::getCountryCode(trim($address[5]));
        }
      
        $orderItemsModel = new OrderItem();
        $lineItems = $orderItemsModel->getOrderItems($submission->id)->toArray();
        $hasLineItems = count($lineItems) ? true : false;
        $langCode = CountryNames::getLanguageCodeByCountryCode($country);
        $language = $langCode? $langCode : $language;

        if (!$hasLineItems && !$hasSubscriptions) {
           wp_send_json_error(array(
                'message' => 'Vivawallet payment requires at least one line item or subscription',
                'payment_error' => true,
                'type' => 'error',
                'form_events' => [
                    'payment_failed'
                ]
            ), 423);
        }

        $currencyIsSupported = $this->checkForSupportedCurrency($submission);
        
        if (!$currencyIsSupported) {
            wp_send_json_error([
                'message' => sprintf(__('%s is not supported by vivawallet', 'vivawallet-payment-for-paymattic'), $submission->currency),
                'payment_error' => true
            ], 423);
        }


        $currencyCode = $this->getCurrencyCode($submission->currency);

        $orderItemModel = new OrderItem();
        $discountItems = $orderItemModel->getDiscountItems($submission->id)->toArray();

        // now construct payment
        $paymentArgs = [];
        $paymentArgs['amount'] = $transaction->payment_total;
        $paymentArgs['customerTrns'] = $hasLineItems ? $this->getCustomerTrns($submission, $lineItems, $discountItems): 'Payment for ' . get_bloginfo('name');
        $paymentArgs['customer'] = $this->getCustomer($submission, $country, $language);
        $paymentArgs['sourceCode'] = $sourceCode;
        $paymentArgs['currencyCode'] = $currencyCode ? $currencyCode : 978;
        $paymentArgs['paymentTimeout'] = 300;
        $paymentArgs['allowRecurring'] = false;

        // make create payment order api call
        $response = (new API())->makeApiCall('checkout/v2/orders', $paymentArgs, $form->ID, 'POST', false, $accessToken);

        if (!isset($response['orderCode'])) {
            wp_send_json_error([
                'message' => $response['message'],
                'payment_error' => true
            ], 423);
        }

        // https://paymattic.com/pricing/?t=fa9c0eb7-d8d6-4a96-9fe7-e87ff32c9037&s=8463337861197764&lang=en-GB&eventId=0&eci=1
      
        $orderCode = Arr::get($response, 'orderCode');

        $updateData = [
            'charge_id'        => $orderCode,
        ];

        $transactionModel = new Transaction();
        $transactionModel->updateTransaction($transaction->id, $updateData);

        // construct payment redirect link
        if ($paymentMode == 'live') {
            $paymentLink = 'https://www.vivapayments.com/web/checkout?ref='.$orderCode;
        } else {
            $paymentLink = 'https://demo.vivapayments.com/web/checkout?ref='. $orderCode;
        }

        do_action('wppayform_log_data', [
            'form_id' => $form->ID,
            'submission_id' => $submission->id,
            'type' => 'activity',
            'created_by' => 'Paymattic BOT',
            'title' => 'vivawallet Payment Redirect',
            'content' => 'User redirect to vivawallet for completing the payment'
        ]);

        wp_send_json_success([
            // 'nextAction' => 'payment',
            'call_next_method' => 'normalRedirect',
            'redirect_url' => $paymentLink,
            'message'      => __('You are redirecting to vivawallet.com to complete the purchase. Please wait while you are redirecting....', 'vivawallet-payment-for-paymattic'),
        ], 200);
    }

    public function getCustomerTrns($submission, $lineItems, $discountItems = [])
    {
        // in lineItems array every item has name and price and quantity
        $customerTrns = '';
        $lineItems = array_map(function ($item) {
            if ($item['type'] == 'tax_line') {
                return $item['item_name'];
            }
            return $item['item_name'] . ' x ' . $item['quantity'] . ' = ' . number_format($item['item_price'] / 100, 2, '.', '');
        }, $lineItems);

        $discountItems = array_map(function ($item) {
            return $item['item_name'];
        }, $discountItems);

        $customerTrns = implode(', ', $lineItems);

        if (count($discountItems)) {
            $customerTrns .= ', Applied Coupons: (' . implode(', ', $discountItems) . ')';
        }
        return $customerTrns;
    }
    public function getCustomer($submission, $country = 'GB', $language = 'en-GB')
    {
        $customer = array(
            'email' => $submission->customer_email,
            'phone' => $submission->customer_phone ? $submission->customer_phone : '0000000000',
            'fullName' => $submission->customer_name ? $submission->customer_name : '',
            'requestLang' => $language,
            'countryCode' => $country,
        );

        return $customer;
    }


    public function checkForSupportedCurrency($submission)
    {
        $currency = $submission->currency;
        $supportedCurrencies = array(
            'EUR',
            'GBP',
            'RON',
            'PLN',
            'CZK',
            'HUF',
            'SEK',
            'DKK',
            'BGN'
        );

        // check currencyis in supported currencies
        if (!in_array($currency, $supportedCurrencies)) {
            return false;
        }

        return true;

    }

    public function getCurrencyCode($currency){
        $currencyCode = array(
            'EUR' => 978,
            'GBP' => 826,
            'RON' => 946,
            'PLN' => 985,
            'CZK' => 203,
            'HUF' => 348,
            'SEK' => 752,
            'DKK' => 208,
            'BGN' => 975
        );

        return $currencyCode[$currency];
    }

    public function handleSessionRedirectBack($data)
    {
        // The URL can be forged. Use only the IDs, and get the payment status from the Viva API.
        $this->confirmPayment(Arr::get($data, 't'), Arr::get($data, 'ocd'));
    }

    /**
     * Get a payment from the Viva API and update the submission that it belongs to.
     *
     * @param mixed $vivaTransactionId Viva transaction ID from the return URL or the webhook
     * @param mixed $orderCode         Viva order code from the return URL or the webhook
     * @return null|\WP_Error WP_Error when Viva could not verify the payment
     */
    public function confirmPayment($vivaTransactionId, $orderCode)
    {
        $vivaTransactionId = strtolower(sanitize_text_field($vivaTransactionId));
        // Keep this a string. MySQL compares charge_id as a number when it gets an integer, and 0 then matches other rows.
        $orderCode = sanitize_text_field($orderCode);
        if (!wp_is_uuid($vivaTransactionId) || !ctype_digit($orderCode)) {
            return null;
        }

        $transaction = (new Transaction())->getTransactionByChargeId($orderCode);
        if (
            !$transaction ||
            $transaction->payment_method != $this->method ||
            in_array($transaction->status, self::SETTLED_STATUSES, true)
        ) {
            return null;
        }

        $submission = (new Submission())->getSubmission($transaction->submission_id);
        if (!$submission) {
            return null;
        }

        if ($transaction->payment_mode != $this->getPaymentMode()) {
            $this->logUnconfirmedPayment($submission, 'mode', sprintf(
                /* translators: 1: Viva transaction ID, 2: payment mode of the submission */
                __('VivaWallet transaction %1$s was not verified, because this submission was made in %2$s mode and the VivaWallet settings now use a different mode.', 'vivawallet-payment-for-paymattic'),
                $vivaTransactionId,
                $transaction->payment_mode
            ));
            return null;
        }

        $payment = (new API())->getTransaction($vivaTransactionId);
        if (is_wp_error($payment)) {
            $this->logUnconfirmedPayment($submission, 'lookup', sprintf(
                /* translators: 1: Viva transaction ID, 2: error message */
                __('VivaWallet transaction %1$s could not be verified: %2$s. The payment status was not changed.', 'vivawallet-payment-for-paymattic'),
                $vivaTransactionId,
                sanitize_text_field($payment->get_error_message())
            ));
            return $payment;
        }

        // handleRedirect() saves the order code as charge_id. This links the payment to one submission.
        if ((string) $payment['orderCode'] !== (string) $transaction->charge_id) {
            return null;
        }

        $updateData = [
            'charge_id'    => $vivaTransactionId,
            'payment_note' => maybe_serialize($payment),
            'card_last_4'  => substr((string) Arr::get($payment, 'cardNumber'), -4),
            'updated_at'   => current_time('mysql')
        ];

        if ($payment['statusId'] === 'E') {
            // Keep the order code, because the customer can still pay this order.
            $updateData['charge_id'] = $orderCode;
            $this->updatePaymentStatus('failed', $updateData, $transaction, $payment);
            return null;
        }

        if ($payment['statusId'] === 'A') {
            // Not final. The error makes Viva send the webhook again.
            return new \WP_Error('vivawallet_payment_in_progress', 'The VivaWallet payment is in progress');
        }

        if ($payment['statusId'] !== 'F') {
            return null;
        }

        $paidAmount = (int) round((float) Arr::get($payment, 'amount') * 100);
        $paidCurrency = (int) Arr::get($payment, 'currencyCode');

        if (
            in_array((int) Arr::get($payment, 'transactionTypeId'), self::NON_PAYMENT_TYPES, true) ||
            $paidCurrency !== $this->getCurrencyCode($submission->currency) ||
            $paidAmount < (int) $transaction->payment_total
        ) {
            $this->logUnconfirmedPayment($submission, 'mismatch', sprintf(
                /* translators: 1: Viva transaction ID, 2: Viva transaction type, 3: amount, 4: ISO 4217 currency number, 5: expected amount, 6: expected currency */
                __('VivaWallet transaction %1$s (type %2$d, %3$s in currency %4$d) does not match the expected payment of %5$s %6$s. The payment was not confirmed.', 'vivawallet-payment-for-paymattic'),
                $vivaTransactionId,
                (int) Arr::get($payment, 'transactionTypeId'),
                number_format($paidAmount / 100, 2, '.', ''),
                $paidCurrency,
                number_format($transaction->payment_total / 100, 2, '.', ''),
                $submission->currency
            ));
            return null;
        }

        $this->updatePaymentStatus('paid', $updateData, $transaction, $payment);
        return null;
    }

    private function logUnconfirmedPayment($submission, $reason, $content)
    {
        // Anyone who knows an order code can repeat the request. Add one note an hour for each reason.
        $key = 'wpf_vivawallet_note_' . $reason . '_' . $submission->id;
        if (get_transient($key)) {
            return;
        }
        set_transient($key, 1, HOUR_IN_SECONDS);

        do_action('wppayform_log_data', [
            'form_id'       => $submission->form_id,
            'submission_id' => $submission->id,
            'type'          => 'activity',
            'created_by'    => 'Paymattic BOT',
            'title'         => 'vivawallet Payment Not Confirmed',
            'content'       => $content
        ]);
    }

    public function handleRefund($refundAmount, $submission, $vendorTransaction)
    {
        $transaction = $this->getLastTransaction($submission->id);
        $this->updateRefund($vendorTransaction['status'], $refundAmount, $transaction, $submission);
    }

    public function updateRefund($newStatus, $refundAmount, $transaction, $submission)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($submission->id);
        if ($submission->payment_status == $newStatus) {
            return;
        }

        $submissionModel->updateSubmission($submission->id, array(
            'payment_status' => $newStatus
        ));

        Transaction::where('submission_id', $submission->id)->update(array(
            'status' => $newStatus,
            'updated_at' => current_time('mysql')
        ));

        do_action('wppayform/after_payment_status_change', $submission->id, $newStatus);

        $activityContent = 'Payment status changed from <b>' . $submission->payment_status . '</b> to <b>' . $newStatus . '</b>';
        $note = wp_kses_post('Status updated by vivawallet.');
        $activityContent .= '<br />Note: ' . $note;
        SubmissionActivity::createActivity(array(
            'form_id' => $submission->form_id,
            'submission_id' => $submission->id,
            'type' => 'info',
            'created_by' => 'vivawallet',
            'content' => $activityContent
        ));
    }

    public function getLastTransaction($submissionId)
    {
        $transactionModel = new Transaction();
        $transaction = $transactionModel->where('submission_id', $submissionId)
            ->first();
        return $transaction;
    }

    /**
     * @param string $status  'paid' or 'failed', from a verified Viva response
     * @param array  $payment The verified Viva response
     */
    private function updatePaymentStatus($status, $updateData, $transaction, $payment)
    {
        $submissionModel = new Submission();
        $submission = $submissionModel->getSubmission($transaction->submission_id);
        $lockedStatuses = array_merge(self::SETTLED_STATUSES, [$status]);

        $updateData['status'] = $status;
        $formDataRaw = $submission->form_data_raw;
        $formDataRaw['vivawallet_ipn_data'] = $updateData;

        // The return URL and the webhook can run at the same time. Only the request that
        // changes this row continues, so the payment hooks fire one time.
        $claimed = $submissionModel->where('id', $transaction->submission_id)
            ->whereNotIn('payment_status', $lockedStatuses)
            ->update(array(
                'payment_status' => $status,
                'form_data_raw'  => maybe_serialize($formDataRaw),
                'updated_at'     => current_time('Y-m-d H:i:s')
            ));

        $transactionModel = new Transaction();
        $transactionModel->where('id', $transaction->id)
            ->whereNotIn('status', $lockedStatuses)
            ->update(array(
                'charge_id'    => $updateData['charge_id'],
                'payment_note' => $updateData['payment_note'],
                'status'       => $status,
                'updated_at'   => current_time('Y-m-d H:i:s')
            ));

        if (!$claimed) {
            return;
        }

        $submission = $submissionModel->getSubmission($transaction->submission_id);
        $transaction = $transactionModel->getTransaction($transaction->id);

        // Pro registers the email notifications of the form on this hook.
        do_action('wppayform/form_submission_activity_start', $transaction->form_id);

        if ($status === 'paid') {
            /* translators: %s: Viva transaction ID */
            $content = sprintf(__('Transaction Marked as paid and vivawallet Transaction ID: %s', 'vivawallet-payment-for-paymattic'), $updateData['charge_id']);
        } else {
            $content = __('Transaction Marked as failed', 'vivawallet-payment-for-paymattic');
        }

        SubmissionActivity::createActivity(array(
            'form_id' => $transaction->form_id,
            'submission_id' => $transaction->submission_id,
            'type' => 'info',
            'created_by' => 'PayForm Bot',
            'content' => $content
        ));

        // This hook will be useful for the developers to do something after the payment is processed
        do_action('wppayform/form_payment_processed', $transaction->form_id, $submission, $payment, $status);

        if ($status === 'failed') {
            do_action('wppayform/form_payment_failed_vivawallet', $submission, $transaction, $transaction->form_id, $updateData);
            do_action('wppayform/form_payment_failed', $submission, $transaction->form_id, $transaction, $this->method);
            return;
        }

        do_action('wppayform/form_payment_success_vivawallet', $submission, $transaction, $transaction->form_id, $updateData);
        do_action('wppayform/form_payment_success', $submission, $transaction, $transaction->form_id, $updateData);
    }

    public function validateSubscription($paymentItems)
    {
        wp_send_json_error(array(
            'message' => __('Subscription with vivawallet is not supported yet!', 'vivawallet-payment-for-paymattic'),
            'payment_error' => true
        ), 423);
    }
}
