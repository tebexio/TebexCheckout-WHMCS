<?php
/**
 * Tebex Checkout Callback Script for WHMCS
 *
 * This file is based on the example WHMCS payment gateawy callback.
 *
 * @see https://developers.whmcs.com/payment-gateways/callbacks/
 *
 * @copyright Copyright (c) WHMCS Limited 2017
 * @license http://www.whmcs.com/license/ WHMCS Eula
 */

// Require libraries needed for gateway module functions.
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

use Tebex\Plugin\PluginEvent;
use Tebex\Webhook\Webhook;
use WHMCS\Database\Capsule;
use const Tebex\Webhook\PAYMENT_COMPLETED;
use const Tebex\Webhook\RECURRING_PAYMENT_ENDED;
use const Tebex\Webhook\RECURRING_PAYMENT_STARTED;
use const Tebex\Webhook\VALIDATION_WEBHOOK;

// Detect module name from filename.
$gatewayModuleName = basename(__FILE__, '.php');

// Fetch gateway configuration parameters.
$gatewayParams = getGatewayVariables($gatewayModuleName);

// Die if module is not active.
if (!$gatewayParams['type']) {
    die("Module Not Activated");
}

// The webhook type constants are defined alongside the Webhooks class, so make sure it is loaded.
class_exists(\Tebex\Webhooks::class);

/**
 * Validate callback authenticity.
 *
 * Every request must carry an X-Signature header that matches the raw request body and the webhook secret, so that
 * only Tebex can report payments. Unless "Verify Webhook IP" is set to Off, the request must also come from a Tebex
 * address. Anything else is rejected with 403 before the body is used.
 */
$json = file_get_contents('php://input');
$incomingSignature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
$remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '';

$rejection = null;
if (!_tebexcheckout_isValidWebhookSignature($json, $incomingSignature, (string) $gatewayParams['webhookSecretKey'])) {
    $rejection = "Hash Verification Failure - Check Webhook Secret Key";
} else if (_tebexcheckout_isWebhookIpCheckEnabled($gatewayParams) && !_tebexcheckout_isTebexWebhookIp($remoteAddr)) {
    $rejection = "IP Verification Failure - " . $remoteAddr . " is not a Tebex webhook address";
}

if ($rejection !== null) {
    http_response_code(403);
    echo $rejection;

    logTransaction($gatewayParams['name'], [
        "remoteAddr" => $remoteAddr,
        "incomingSignature" => $incomingSignature,
        "incomingJson" => $json,
    ], "Rejected: " . $rejection);

    $event = new PluginEvent($gatewayParams['accountID'], "WARNING", $rejection);
    $event = $event->withMetadata([
        "remoteAddr" => $remoteAddr,
        "incomingSignature" => $incomingSignature,
        "incomingJson" => $json,
    ]);
    $event = $event->withFrameworkVersion("Not Available")->withPluginVersion(TEBEXCHECKOUT_VERSION)->withRuntimeVersion(phpversion());
    $event->send();

    exit;
}

try {
    $webhook = Webhook::fromJson($json);
} catch (\Throwable $e) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Invalid webhook: " . $e->getMessage()
    ]);
    exit;
}

// Validation webhook wants us to return the ID in a json format to confirm the endpoint works
if ($webhook->isType(VALIDATION_WEBHOOK)) {
    echo json_encode(["id" => $webhook->getId()]);

    $event = new PluginEvent($gatewayParams['accountID'], "INFO", "Validation success");
    $event = $event->withFrameworkVersion("Not Available")->withPluginVersion(TEBEXCHECKOUT_VERSION)->withRuntimeVersion(phpversion());
    $event->send();
    return;
}

/**
 * Log Transaction.
 *
 * Add an entry to the Gateway Log for debugging purposes.
 *
 * The debug data can be a string or an array. In the case of an
 * array it will be
 *
 * @param string $gatewayName        Display label
 * @param string|array $debugData    Data to log
 * @param string $transactionStatus  Status
 */
logTransaction($gatewayParams['name'], $json, $webhook->getType());

if ($webhook->isTypeOfRecurringPayment()) {
    // Add subscription ID to a recurring payment product if applicable

    switch ($webhook->getType()) {
        case RECURRING_PAYMENT_STARTED:
            $subject = $webhook->getSubject();
            $lastPayment = $subject->getLastPayment();

            // identify the internal WHMCS product associated with the subscription and apply our subscription id
            $products = $lastPayment->getProducts();
            foreach ($products as $paidProduct) {
                $recurringProductType = $paidProduct["custom"]["type"] ?? null; // hosting, addon, etc. included when we built the initial basket for the invoice
                $recurringProductRelid = $paidProduct["custom"]["relid"] ?? null;

                if ($recurringProductType == "hosting") {
                    Capsule::table('tblhosting')->where('id', '=', intval($recurringProductRelid))->update([
                        'subscriptionid' => $subject->getReference(),
                    ]);
                } else if ($recurringProductType == "addon") {
                    Capsule::table('tblhostingaddons')->where('id', '=', intval($recurringProductRelid))->update([
                        'subscriptionid' => $subject->getReference(),
                    ]);
                } else if ($recurringProductType == "lineitem") {
                    //NOOP support for lineitems included with subscription items
                } else { // unrecognized product type is being sent with a subscription payment, should be a hosting or a addon.
                    logModuleCall("Tebex Checkout", "unrecognized product type for subscription. supported products are 'hosting', 'addon', and 'lineitem'.", $webhook, $subject, $subject, "", "");
                    http_response_code(400);
                    echo json_encode([
                        "success" => false,
                        "message" => "unrecognized product type for subscription '" . $recurringProductType . "' supported products are 'hosting', 'addon', and 'lineitem'"
                    ]);

                    $event = new PluginEvent($gatewayParams['accountID'], "ERROR", "unrecognized product type for subscription: " . $recurringProductType);
                    $event = $event->withFrameworkVersion("Not Available")->withPluginVersion(TEBEXCHECKOUT_VERSION)->withRuntimeVersion(phpversion());
                    $event->send();
                    return;
                }
            }
            break;
        case RECURRING_PAYMENT_ENDED:
            //TODO
            break;
        default:
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "Unsupported recurring webhook type: " . $webhook->getType()
            ]);
    }
}

else if ($webhook->isType(PAYMENT_COMPLETED)) {
    // Handle payment notification webhooks, we need to update the paid invoice to have a status of Paid.
    $paymentSubject = $webhook->getSubject();
    $custom = $paymentSubject->getCustom();
    if (is_string($custom)) {
        $custom = json_decode($custom, true);
    }
    $custom = is_array($custom) ? $custom : [];

    $invoiceId = $custom["invoiceId"] ?? null;
    $transactionId = $paymentSubject->getTransactionId();

    // Tebex's gateway fee comes out of the merchant's payout rather than being added to the customer's price, so it is
    // recorded as the transaction fee and never taken off the amount applied to the invoice.
    $paymentFee = floatval($paymentSubject->getFees()["gateway"]["amount"] ?? 0);
    $transactionStatus = $paymentSubject->getStatus()["description"] == "Complete" ? 'Success' : 'Failure';

    /**
     * Validate Callback Invoice ID.
     *
     * Checks invoice ID is a valid invoice number. Note it will count an
     * invoice in any status as valid.
     *
     * Performs a die upon encountering an invalid Invoice ID.
     *
     * Returns a normalised invoice ID.
     *
     * @param int $invoiceId Invoice ID
     * @param string $gatewayName Gateway Name
     */
    $invoiceId = checkCbInvoiceID($invoiceId, $gatewayParams['name']);

    /**
     * Check Callback Transaction ID.
     *
     * Performs a check for any existing transactions with the same given
     * transaction number.
     *
     * Performs a die upon encountering a duplicate.
     *
     * @param string $transactionId Unique Transaction ID
     */
    checkCbTransID($transactionId);

    /**
     * Work out how much of the invoice this payment covers.
     *
     * Baskets created by 2.1.3 and later charge exactly the invoice's balance due and carry that amount in their custom
     * data, so that is what was paid regardless of how Tebex reports tax and fees. Older baskets don't carry it: for
     * those, apply what the customer paid, capped at the invoice's balance.
     */
    if (isset($custom["amount"])) {
        $paymentAmount = round(floatval($custom["amount"]), 2);

        // A basket built to pay this amount should never be priced below it. If it was, e.g. after a discount applied at
        // checkout, leave the invoice for the merchant to review instead of marking it paid.
        $price = $paymentSubject->getPrice();
        $sameCurrency = isset($custom["currency"], $price["currency"]) && strcasecmp($custom["currency"], $price["currency"]) === 0;
        if ($sameCurrency && round(floatval($price["amount"]), 2) < $paymentAmount) {
            logTransaction($gatewayParams['name'], $json, "Underpaid: not applied to invoice " . $invoiceId . ", review manually");
            http_response_code(400);
            echo json_encode([
                "success" => false,
                "message" => "Payment amount is less than invoice amount"
            ]);
            return;
        }
    } else {
        $invoice = localAPI("GetInvoice", ["invoiceid" => $invoiceId]);
        $paymentAmount = round(min(floatval($invoice["balance"]), floatval($paymentSubject->getPricePaid()["amount"])), 2);
    }

    if ($transactionStatus == "Success") {
        if ($paymentAmount > 0) {
            /**
             * Add Invoice Payment.
             *
             * Applies a payment transaction entry to the given invoice ID.
             *
             * @param int $invoiceId         Invoice ID
             * @param string $transactionId  Transaction ID
             * @param float $paymentAmount   Amount paid (defaults to full balance)
             * @param float $paymentFee      Payment fee (optional)
             * @param string $gatewayModule  Gateway module name
             */
            addInvoicePayment(
                $invoiceId,
                $transactionId,
                $paymentAmount,
                $paymentFee,
                $gatewayModuleName
            );
        } else {
            // an empty amount would default to the invoice's full balance, so never pass one on
            logTransaction($gatewayParams['name'], $json, "No amount to apply to invoice " . $invoiceId);
        }
    }

    http_response_code(200);
}

else { // Handle unrecognized webhooks
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Unsupported webhook type: " . $webhook->getType()
    ]);
}
