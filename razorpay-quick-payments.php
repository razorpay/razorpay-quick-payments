<?php

/**
 * Plugin Name: Razorpay Quick Payments
 * Plugin URI: https://github.com/razorpay/razorpay-quick-payments
 * Description: Quick Payments for Wordpress, by Razorpay.
 * Version: 1.3.3
 * Author: Team Razorpay
 * Author URI: https://razorpay.com/about/
 * License: GPL2
 */

require_once __DIR__.'/razorpay-php/Razorpay.php';
use Razorpay\Api\Api;

require_once __DIR__.'/includes/razorpay-settings.php';
session_start();


add_action('plugins_loaded', 'wordpressRazorpayInit', 0); // not sure if this is the right hook

function wordpressRazorpayInit()
{
    header('Set-Cookie: ' . session_name() . '=' . session_id() . '; HttpOnly; SameSite=None; Secure; HttpOnly;');
    add_action('admin_enqueue_scripts', 'enqueueScripts' );//admin-page
    add_action('wp_enqueue_scripts', 'enqueueScripts' );//front-end
    add_action('login_enqueue_scripts', 'enqueueScripts' );//login page

    // Adding constants
    if (!defined('RZP_BASE_NAME'))
    {
        define('RZP_BASE_NAME', plugin_basename(__FILE__));
    }

    if (!defined('RZP_REDIRECT_URL'))
    {
        // admin-post.php is a file that contains methods for us to process HTTP requests
        define('RZP_REDIRECT_URL', esc_url( admin_url('admin-post.php') ));
    }

    // The main plug in class
    class WP_Razorpay
    {
        public function __construct()
        {
            $this->id = 'razorpay';
            $this->method = 'Razorpay';
            $this->icon = plugins_url('images/logo.png', __FILE__);
            $this->has_fields = false;

            // initializing our object with all the setting variables
            $this->title = get_option('title_field');
            $this->description = get_option('description_field');
            $this->keyID = get_option('key_id_field');
            $this->keySecret = get_option('key_secret_field');
            $this->paymentAction = get_option('payment_action_field');
            $this->currencyAction = get_option('currency_action_field');

            // The checkout function is released when the pay now button is clicked
            $this->liveurl = 'https://checkout.razorpay.com/v1/checkout.js';

            $this->message = "";

            // Creates the settings page
            $settings = new RZP_Settings();

            // Creates a customizable tag for us to place our pay button anywhere using [RZP]
            add_shortcode('RZP', array($this, 'checkout'));
            // admin-post.php fires these hooks only for that endpoint, which scopes order
            // creation to the plugin's own AJAX call. Running it on `init` exposed it to
            // any front-end URL carrying ?page_id= (STRIX-14845).
            add_action('admin_post_create_order', array($this, 'razorpayOrderCreationResponse'));
            add_action('admin_post_nopriv_create_order', array($this, 'razorpayOrderCreationResponse'));
            // check_razorpay_response is called when form data is sent to admin-post.php
            add_action('init', array($this, 'wpCheckRazorpayResponse'),10);
            // Adding links on the plugin page for docs, support and settings
            add_filter('plugin_action_links_' . RZP_BASE_NAME, array($this, 'razorpayPluginLinks'));
        }

        /**
         * Creating the settings link from the plug ins page
        **/
        function razorpayPluginLinks($links)
        {
            $pluginLinks = array(
                            'settings' => '<a href="'. esc_url(admin_url('admin.php?page=razorpay')) .'">Settings</a>',
                            'docs'     => '<a href="https://github.com/razorpay/razorpay-quick-payments">Docs</a>',
                            'support'  => '<a href="https://razorpay.com/contact/">Support</a>'
                        );

            $links = array_merge($links, $pluginLinks);

            return $links;
        }

        /**
         * This method is used to generate the pay button using wordpress shortcode [RZP]
        **/
        function checkout()
        {
            $html = $this->generateRazorpayOrderForm();
            return $html;
        }

        /**
         * Generates the order form
        **/
        function generateRazorpayOrderForm()
        {
            $pageID = get_the_ID();

            $metadata = get_post_meta($pageID);

            $amount = $this->getAmount($metadata);

            if (isset($this->keyID) && isset($this->keySecret) && $amount!=null)
            {
                $buttonHtml = file_get_contents(__DIR__.'/frontend/checkout.phtml');

                // Replacing placeholders in the HTML with PHP variables for the form to be handled correctly
                $keys = array("#liveurl#", "#redirectUrl#", "#pageID#");
                $values = array($this->liveurl, RZP_REDIRECT_URL, $pageID);

                $html = str_replace($keys, $values, $buttonHtml);

                return $html;
            }

            return null;
        }

        /**
         * Returns the requested post only if the current visitor may pay for it.
         *
         * Guests must be able to check out, so this cannot require a login. It applies
         * the visibility rules WordPress would apply to the page itself, because
         * get_post_meta() and get_the_title() do not enforce any (Strix #14799).
         **/
        function getPayablePost($pageID)
        {
            // Reject anything that is not a plain positive integer, including arrays.
            // An ID of 0 must never reach get_post(), which would use the global post.
            if (is_string($pageID) === false or ctype_digit($pageID) === false or (int) $pageID === 0)
            {
                return null;
            }

            $post = get_post((int) $pageID);

            if (empty($post) === true)
            {
                return null;
            }

            // Checked for everyone: the status and read_post checks below ignore the post
            // type, so they would let through internal types such as menu items.
            if ($this->isPostTypeViewable($post) === false)
            {
                return null;
            }

            // read_post keeps private pages and draft previews working for permitted users
            if ($this->isPostStatusViewable($post) === false and current_user_can('read_post', $post->ID) === false)
            {
                return null;
            }

            if (post_password_required($post) === true)
            {
                return null;
            }

            return $post;
        }

        /**
         * Whether the post type has front-end pages. is_post_type_viewable() was added
         * in WordPress 4.4, older versions get the same rule.
         **/
        function isPostTypeViewable($post)
        {
            $postType = get_post_type_object($post->post_type);

            if (empty($postType) === true)
            {
                return false;
            }

            if (function_exists('is_post_type_viewable') === true)
            {
                return is_post_type_viewable($postType);
            }

            return ($postType->publicly_queryable or ($postType->_builtin and $postType->public));
        }

        /**
         * Whether the post status is public. is_post_status_viewable() was added in
         * WordPress 5.7, older versions get the same rule.
         **/
        function isPostStatusViewable($post)
        {
            // get_post_status() resolves attachments to the status of their parent
            $postStatus = get_post_status_object(get_post_status($post));

            if (empty($postStatus) === true)
            {
                return false;
            }

            if (function_exists('is_post_status_viewable') === true)
            {
                return is_post_status_viewable($postStatus);
            }

            if ($postStatus->internal or $postStatus->protected)
            {
                return false;
            }

            return ($postStatus->publicly_queryable or ($postStatus->_builtin and $postStatus->public));
        }

        function razorpayOrderCreationResponse()
        {
            if (empty($_GET['page_id']) === false)
            {
                // Random order ID
                $orderID = (string)mt_rand(0, mt_getrandmax());

                $post = $this->getPayablePost($_GET['page_id']);

                $amount = 0;

                if ($post !== null)
                {
                    $pageID = $post->ID;

                    $metadata = get_post_meta($pageID);

                    $amount = $this->getAmount($metadata);
                }

                if ($amount <= 0)
                {
                    // One message for every rejection, so that a caller cannot tell a
                    // hidden post from a missing one. Sent as a 200 because
                    // checkout.phtml only handles successful responses.
                    $razorpayArgs['error'] = 'Payment is not available for this page.';
                }
                else
                {
                    $productInfo = $this->getProductDecription($metadata, $pageID);

                    $name = $this->getProductName($metadata);

                    $api = new Api($this->keyID, $this->keySecret);

                    // Calls the helper function to create order data
                    $data = $this->getOrderCreationData($orderID, $amount);

                    try
                    {

                        $razorpayOrder = $api->order->create($data);

                        // wpCheckRazorpayResponse() has already closed the session on init, so
                        // reopen it to store the order. The cookie was sent on plugins_loaded;
                        // sending it again here would drop its SameSite=None attribute.
                        // Without the session the payment could not be verified, so stop
                        // before the customer is asked to pay.
                        if (session_status() !== PHP_SESSION_ACTIVE and session_start(array('use_cookies' => 0)) === false)
                        {
                            throw new Exception('the session could not be reopened');
                        }
                    }
                    catch (Exception $e)
                    {
                        // The exception can carry request detail; keep it server-side and
                        // return a generic message to the (unauthenticated) caller.
                        error_log('Razorpay Quick Payments: order creation failed: ' . $e->getMessage());
                        $razorpayArgs['error'] = 'Unable to create the order. Please try again.';
                    }

                    if (isset($razorpayArgs['error']) === false)
                    {

                        // Keep every order of this session, so that starting a second
                        // checkout does not break verification of the first
                        $_SESSION['rzp_QP_orders'][$razorpayOrder['id']] = $amount;
                        if( ! function_exists('get_plugin_data') ){
                            require_once( ABSPATH . 'wp-admin/includes/plugin.php' );
                        }

                        $mod_version = get_plugin_data(plugin_dir_path(__FILE__) . 'razorpay-quick-payments.php')['Version'];

                        $wp_version = get_bloginfo( 'version' );

                        $razorpayArgs = array(
                            'key'         => $this->keyID,
                            'name'        => $name,
                            'amount'      => $amount,
                            'currency'    => $this->currencyAction,
                            'description' => $productInfo,
                            'order_id'    => $razorpayOrder['id'],
                            'notes'       => [
                                'quick_payment_order_id' => $orderID
                            ],
                            '_'           => [
                                'integration'                   => 'Quick Payment',
                                'integration_version'           => $mod_version,
                                'integration_parent_version'    => $wp_version,
                            ],
                        );
                    }
                }

                // Post meta is untrusted (WordPress does not sanitise unregistered
                // meta). Hex-escape HTML-significant characters so a value can never
                // break out of the JSON body. wp_json_encode (not json_encode) retries
                // after sanitising invalid UTF-8, so a malformed meta value cannot turn
                // into a silent empty response.
                $json = wp_json_encode(
                    $razorpayArgs,
                    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                );

                if ($json === false)
                {
                    $json = wp_json_encode(array('error' => 'Could not encode order response'));
                }

                header('Content-Type: application/json');
                header('X-Content-Type-Options: nosniff');

                echo $json;
                exit;
            }
        }

        /**
         * Returns the 'amount' custom field in the smallest currency unit, or 0 if it
         * is missing or not a number
         **/
        function getAmount($metadata)
        {
            if (isset($metadata['amount'][0]) === false)
            {
                return 0;
            }

            return (int) (number_format((float) $metadata['amount'][0] * pow(10, (int)$this->getCurrencyObject()['exponent']), 0, ".", ""));
        }

        function getProductName($metadata)
        {
            // Set custom field on page called 'name' to name of the product or whatever you like
            if (isset($metadata['name'][0]) and !empty($metadata['name'][0]))
            {
                $name = $metadata['name'][0];
            }

            // If name isn't set, default is the title of the page
            else
            {
                $name = get_bloginfo('name');
            }

            return $name;
        }

        function getProductDecription($metadata, $pageId)
        {
            // Set custom field on page called 'name' to name of the product or whatever you like
            if (isset($metadata['description'][0]) and !empty($metadata['description'][0]))
            {
                $description = $metadata['description'][0];
            }

            // If name isn't set, default is the title of the page
            else
            {
                $description = get_the_title($pageId);
            }

            return $description;
        }

        /**
         * Creates orders API data
         **/
        function getOrderCreationData($orderID, $amount)
        {
            $data = array(
                'receipt'         => $orderID,
                'amount'          => $amount,
                'currency'        => $this->currencyAction,
                'payment_capture' => ($this->paymentAction === 'authorize') ? 0 : 1
            );

            return $data;
        }

        /**
         * This method is used to verify the signature given by Razorpay's Order's API
         **/
        function wpCheckRazorpayResponse()
        {
            $attributes = $this->getPostAttributes();

            if (!empty($attributes))
            {
                $api = new Api($this->keyID, $this->keySecret);

                $orders = isset($_SESSION['rzp_QP_orders']) ? $_SESSION['rzp_QP_orders'] : array();

                // Checkouts started on 1.3.1 or older, before the plugin was updated
                if (isset($_SESSION['rzp_QP_order_id'], $_SESSION['rzp_QP_amount']))
                {
                    $orders += array($_SESSION['rzp_QP_order_id'] => $_SESSION['rzp_QP_amount']);
                }

                $success = false;

                // The signature covers the order ID, so it only matches the order that was paid
                foreach ($orders as $orderID => $orderAmount)
                {
                    try
                    {
                        $api->utility->verifyPaymentSignature($attributes + array('razorpay_order_id' => $orderID));

                        $success = true;
                        $amount = $orderAmount / pow(10, (int)$this->getCurrencyObject()['exponent']); // paise to rupees
                        break;
                    }
                    catch(Exception $e)
                    {
                        // Not this order, try the next one
                    }
                }

                if ($success === false)
                {
                    error_log('Razorpay Quick Payments: signature verification failed for all ' . count($orders) . ' orders in the session');
                    $error = 'Payment could not be verified. Please contact the store owner.';
                }

                if ($success === true)
                {
                    $this->message = "Thank you for shopping with us. Your account has been charged and your transaction is successful. We will be processing your order soon."
                    . "<br><br>" . "Transaction ID : " . esc_html($attributes['razorpay_payment_id']) . "<br><br>" . "Order Amount: " . get_option('currency_action_field') . " " . $amount;
                }
                else
                {
                    $this->message = 'Thank you for shopping with us. However, the payment failed.\n' . $error ;
                }

                // Appending script tags to handle if output is not returned to ajax response.
                // The message is interpolated into a JavaScript string literal, so encode
                // it for that context rather than emitting it raw.
                $encodedMessage = wp_json_encode($this->message, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

                if ($encodedMessage === false)
                {
                    $encodedMessage = '""';
                }

                $this->message = "<script>var displayRzpModal = " . $encodedMessage . ";</script>";

                echo ($this->message);
            }
            session_write_close();
        }

        function getCurrencyObject()
        {
            $supported_currencies = json_decode(file_get_contents(__DIR__ . "/supported-currencies.json"), true)['supported-currencies'];

            $currency_code = get_option('currency_action_field');

            $currency_object = null;

            foreach($supported_currencies as $supported_currency)
            {
                if ($supported_currency['iso_code'] === $currency_code)
                {
                    $currency_object = $supported_currency;
                    break;
                }
            }
            
            return $currency_object;
        }

        protected function getPostAttributes()
        {
            if (isset($_REQUEST['rzp_QP_form_submit']) and isset($_REQUEST['razorpay_payment_id']))
            {
                return array(
                    'razorpay_payment_id' => sanitize_text_field($_POST['razorpay_payment_id']),
                    'razorpay_signature'  => sanitize_text_field($_POST['razorpay_signature'])
                );
            }

            return array();
        }
    }

    return new WP_Razorpay();
}
function enqueueScripts() {
    wp_enqueue_script('jquery');
}
