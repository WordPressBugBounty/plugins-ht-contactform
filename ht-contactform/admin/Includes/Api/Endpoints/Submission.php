<?php

namespace HTContactFormAdmin\Includes\Api\Endpoints;

use HTContactFormAdmin\Includes\Models\Form as FormModel;
use HTContactFormAdmin\Includes\Models\Entries;
use HTContactFormAdmin\Includes\Services\Helper;
use HTContactFormAdmin\Includes\Services\Mailer;
use HTContactFormAdmin\Includes\Services\Webhook;
use HTContactForm\Services\FileManager;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use WP_Post;

/**
 * Form Submission API Handler Class
 * 
 * Handles all REST API endpoints for form submission management including CRUD operations.
 */
class Submission {
    //-------------------------------------------------------------------------
    // PROPERTIES
    //-------------------------------------------------------------------------
    
    /** @var string REST API namespace */
    private $namespace = 'ht-form/v1';

    /** @var self|null Singleton instance */
    private static $instance = null;
    
    /** @var FormModel Form model instance */
    private $form;
    /** @var Entries Form Entries instance */
    private $entries;

    //-------------------------------------------------------------------------
    // INITIALIZATION
    //-------------------------------------------------------------------------
    
    /**
     * Get singleton instance
     * 
     * @return self
     */
    public static function get_instance() {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     * 
     * Initializes the class and sets up WordPress hooks
     */
    public function __construct() {
        $this->form = FormModel::get_instance();
        $this->entries = Entries::get_instance();
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    /**
     * Register REST API routes
     * 
     * Sets up all the REST API endpoints for form management
     */
    public function register_routes() {
        $routes = [
            // Form submission - public endpoint
            [
                'endpoint' => '/submission',
                'methods'  => 'POST',
                'callback' => 'submit_form',
                'permission_callback' => [$this, 'check_permission']
            ],
        ];

        foreach ($routes as $route) {
            register_rest_route($this->namespace, $route['endpoint'], [
                'methods'             => $route['methods'],
                'callback'            => [$this, $route['callback']],
                'permission_callback' => [$this, 'check_permission'],
                'args'                => $route['args'] ?? []
            ]);
        }
    }

    //-------------------------------------------------------------------------
    // VALIDATION & PERMISSIONS
    //-------------------------------------------------------------------------
    
    /**
     * Validate that the provided ID is numeric
     * 
     * @param mixed $param Parameter to validate
     * @return bool Whether the parameter is numeric
     */
    public function validate_numeric_id($param) {
        return is_numeric($param);
    }

    /**
     * Check if current user has permission to access endpoints
     * 
     * @return bool Whether user has manage_options capability
     */
    public function check_permission() {
        // Submissions are allowed for everyone, but we may add spam protection here
        return true;
    }

    //-------------------------------------------------------------------------
    // MAIN OPERATIONS
    //-------------------------------------------------------------------------
    
    /**
     * Submit form
     * 
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error Response with submitted form data or error
     */
    public function submit_form($request) {
        // Process the submission
        try {
            $form_data = $request->get_params();
            $form_id = absint($form_data['ht_form_id']);

            // Refresh user agent from current request
            Helper::refresh_user_agent($request);

            // Get Form Data
            // Return the form if not found
            $form = $this->form->get($form_id);
            if (is_wp_error($form)) {
                return $form;
            }

            // Check form restrictions
            $settings = $form['settings'] ?? [];
            $restriction_settings = $settings->form_restriction['settings'] ?? [];
            // IP restrictions
            if(!empty($restriction_settings['enable_ip_restriction'])) {
                $ip_restrictions_check = apply_filters('ht_form_submission_ip_restrictions_check', null, $restriction_settings);
                if (is_wp_error($ip_restrictions_check)) {
                    return $ip_restrictions_check;
                }
            }
            // Country restrictions
            if(!empty($restriction_settings['enable_country_restriction'])) {
                $country_restrictions_check = apply_filters('ht_form_submission_country_restrictions_check', null, $restriction_settings);
                if (is_wp_error($country_restrictions_check)) {
                    return $country_restrictions_check;
                }
            }

            // Check honeypot field - if it's filled, it's probably a bot
            if (isset($form_data['ht_form_hp_email']) && !empty($form_data['ht_form_hp_email'])) {
                return new WP_Error(
                    'honeypot_filled',
                    __('Spam detected. Please try again.', 'ht-contactform'),
                    ['status' => 400]
                );
            }

            // Check for minimum submission time if enabled
            $settings = $form['settings'] ?? [];
            $spam_settings = $settings->spam_protection['settings'] ?? [];
            
            if (!empty($spam_settings['enable_minimum_time_to_submit']) && 
                !empty($spam_settings['minimum_time_to_submit']) && 
                !empty($form_data['ht_form_timestamp'])) {
                
                $min_seconds = (int) $spam_settings['minimum_time_to_submit'];
                $submit_timestamp = (int) $form_data['ht_form_timestamp'];
                $current_time = time();
                $elapsed_time = $current_time - $submit_timestamp;
                
                // If submission is too quick, treat as spam
                if ($elapsed_time < $min_seconds) {
                    return new WP_Error(
                        'submission_too_quick',
                        __('Submission was too quick. Please wait a moment and try again.', 'ht-contactform'),
                        ['status' => 400]
                    );
                }
            }

            // Remove honeypot and timestamp fields from the submission data
            unset($form_data['ht_form_hp_email'], $form_data['ht_form_timestamp']);

            // Verify the captcha. Whether one is required is decided by the form
            // configuration, so a request that omits the token fails here.
            $captcha_result = Helper::verify_form_captcha($form['fields'], $form_data);
            if ($captcha_result !== true) {
                return new WP_Error(
                    $captcha_result['code'],
                    $captcha_result['message'],
                    ['status' => $captcha_result['status']]
                );
            }

            // Remove captcha responses from the submission data
            unset($form_data['g-recaptcha-response']);
            unset($form_data['h-captcha-response']);
            unset($form_data['cf-turnstile-response']);
            $captcha_field = Helper::get_form_captcha_field($form['fields']);
            if (!empty($captcha_field)) {
                unset($form_data[$captcha_field['name']]);
            }

            // Sanitize Form Data (raw values are kept for conditional logic in validate_data)
            $raw_form_data = $form_data;
            $form_data = $this->sanitize_data($form_id, $form_data, $form['fields']);

            // Validate form data
            if (empty($form_data) || empty($form_data['form_id'])) {
                return new WP_Error(
                    'invalid_form_data',
                    __('Form data or form ID is missing', 'ht-contactform'),
                    ['status' => 400]
                );
            }

            $form_id = absint($form_data['form_id']);
            
            // Check for unique email
            // $this->check_unique_email($form, $form_data);
            
            if (is_wp_error($form)) {
                return $form;
            }
            // Basic validation
            $errors = $this->validate_data($form_data, $form, $raw_form_data);
            
            if (!empty($errors)) {
                return new WP_Error(
                    'validation_failed',
                    __('Form validation failed', 'ht-contactform'),
                    [
                        'status' => 400,
                        'errors' => $errors
                    ]
                );
            }

            $form_data = $this->handle_files_upload($form_data, $form);
            
            // Process form actions (email, storage, etc.)
            $actions_result = $this->process_form_actions($form_data, $form);
            if (is_wp_error($actions_result)) {
                // Generic message: don't tell visitors about storage internals; the real cause is in the error log.
                return new WP_Error(
                    'submission_failed',
                    __('An error occurred while processing your submission. Please try again.', 'ht-contactform'),
                    ['status' => 500]
                );
            }

            $form_confirmation = (object) $form['settings']->confirmation['settings'];
            $confirmation = [
                'type'=> $form_confirmation->confirmation_type,
                'message'=> $form_confirmation->confirmation_message,
                'page' => get_permalink(absint($form_confirmation->confirmation_page)),
                'redirect'=> $form_confirmation->confirmation_redirect,
                'newTab'=> $form_confirmation->confirmation_new_tab,
            ];
            
            // Return success response
            return new WP_REST_Response([
                'success' => true,
                'confirmation' => $confirmation
            ], 200);
            
        } catch (\Exception $e) {
            return new WP_Error(
                'submission_error',
                $e->getMessage(),
                ['status' => 500]
            );
        }
    }

    
    /**
     * Sanitize form submission data
     *
     * @param array $form_data Raw form data submitted by the user
     * @return array Sanitized form data
     */
    public function sanitize_data($form_id, $form_data, $fields) {
        // Sanitize Form Data
        $sanitized_data = [];

        // Preserve form_id and reference fields
        $sanitized_data['form_id'] = $form_id;
        $sanitized_data['_wp_http_referer'] = !empty($form_data['_wp_http_referer']) ? 
            sanitize_text_field($form_data['_wp_http_referer']) : '';

        if (!empty($fields)) {
            // Loop through form fields and sanitize based on field type
            foreach ($fields as $field) {
                $field_name = $field['settings']['name_attribute'] ?? '';
                $field_type = $field['type'];
                // Skip if field doesn't exist in submission (but allow empty arrays for chained_select)
                if (empty($form_data[$field_name]) && $field_type !== 'chained_select') {
                    continue;
                }
                // For chained_select, ensure we have an array even if empty
                if ($field_type === 'chained_select' && !isset($form_data[$field_name])) {
                    continue;
                }
                
                // Sanitize based on field type
                switch ($field_type) {
                    case 'email':
                        $sanitized_data[$field_name] = sanitize_email($form_data[$field_name]);
                        break;
                        
                    case 'textarea':
                        $sanitized_data[$field_name] = sanitize_textarea_field($form_data[$field_name]);
                        break;
                        
                    case 'number':
                        $sanitized_data[$field_name] = is_numeric($form_data[$field_name]) ? 
                            floatval($form_data[$field_name]) : '';
                        break;
                        
                    case 'tel':
                    case 'phone':
                        // Basic phone sanitization (keeping only digits, plus, dashes, and parentheses)
                        $sanitized_data[$field_name] = preg_replace('/[^0-9\+\-\(\) ]/', '', $form_data[$field_name]);
                        break;
                        
                    case 'url':
                        $sanitized_data[$field_name] = sanitize_url($form_data[$field_name]);
                        break;
                        
                    case 'multiple_choices':
                    case 'checkboxes':
                    case 'radio':
                    case 'ratings':
                        // For multi-value fields like checkboxes
                        if (is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = array_map('sanitize_text_field', $form_data[$field_name]);
                        } else {
                            $sanitized_data[$field_name] = sanitize_text_field($form_data[$field_name]);
                        }
                        break;
                        
                    case 'date':
                        // Simple date validation (basic format check)
                        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $form_data[$field_name])) {
                            $sanitized_data[$field_name] = $form_data[$field_name];
                        } else {
                            $sanitized_data[$field_name] = '';
                        }
                        break;
                        
                    case 'file':
                        // Files should be handled separately via $_FILES
                        $sanitized_data[$field_name] = '';
                        break;
                        
                    case 'name':
                        // For name fields with multiple components
                        if (is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = [];
                            foreach ($form_data[$field_name] as $name_key => $name_value) {
                                $sanitized_data[$field_name][$name_key] = sanitize_text_field($name_value);
                            }
                        } else {
                            $sanitized_data[$field_name] = sanitize_text_field($form_data[$field_name]);
                        }
                        break;

                    case 'address':
                        // For name fields with multiple components
                        if (is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = [];
                            foreach ($form_data[$field_name] as $name_key => $name_value) {
                                $sanitized_data[$field_name][$name_key] = sanitize_text_field($name_value);
                            }
                        } else {
                            $sanitized_data[$field_name] = sanitize_text_field($form_data[$field_name]);
                        }
                        break;

                    case 'file_upload':
                    case 'image_upload':
                        if(is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = [];
                            foreach ($form_data[$field_name] as $file_value) {
                                $sanitized_data[$field_name][] = esc_url_raw($file_value);
                            }
                        } else {
                            $sanitized_data[$field_name] = esc_url_raw($form_data[$field_name]);
                        }
                        break;

                    case 'repeater':
                        // For repeater fields with multiple rows of sub-fields
                        if (is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = [];
                            $sub_fields = $field['settings']['sub_fields'] ?? [];

                            foreach ($form_data[$field_name] as $row_index => $row_data) {
                                if (!is_array($row_data)) {
                                    continue;
                                }

                                $sanitized_row = [];
                                foreach ($sub_fields as $sub_field) {
                                    $sub_field_name = $sub_field['settings']['name_attribute'] ?? $sub_field['id'];

                                    if (!isset($row_data[$sub_field_name])) {
                                        continue;
                                    }

                                    $sub_field_value = $row_data[$sub_field_name];
                                    $sub_field_type = $sub_field['type'];

                                    // Sanitize based on sub-field type
                                    switch ($sub_field_type) {
                                        case 'email':
                                            $sanitized_row[$sub_field_name] = sanitize_email($sub_field_value);
                                            break;
                                        case 'textarea':
                                            $sanitized_row[$sub_field_name] = sanitize_textarea_field($sub_field_value);
                                            break;
                                        case 'number':
                                            $sanitized_row[$sub_field_name] = is_numeric($sub_field_value) ?
                                                floatval($sub_field_value) : '';
                                            break;
                                        case 'url':
                                            $sanitized_row[$sub_field_name] = sanitize_url($sub_field_value);
                                            break;
                                        case 'tel':
                                        case 'phone':
                                            $sanitized_row[$sub_field_name] = preg_replace('/[^0-9\+\-\(\) ]/', '', $sub_field_value);
                                            break;
                                        case 'checkboxes':
                                        case 'multiple_choices':
                                            if (is_array($sub_field_value)) {
                                                $sanitized_row[$sub_field_name] = array_map('sanitize_text_field', $sub_field_value);
                                            } else {
                                                $sanitized_row[$sub_field_name] = sanitize_text_field($sub_field_value);
                                            }
                                            break;
                                        default:
                                            $sanitized_row[$sub_field_name] = sanitize_text_field($sub_field_value);
                                            break;
                                    }
                                }

                                $sanitized_data[$field_name][] = $sanitized_row;
                            }
                        }
                        break;

                    case 'post_select':
                        // Sanitize post selection value (post title)
                        $sanitized_data[$field_name] = sanitize_text_field($form_data[$field_name]);
                        break;

                    case 'color':
                        // Validate and sanitize hex color value
                        $color_value = $form_data[$field_name];
                        if (preg_match('/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/', $color_value)) {
                            $sanitized_data[$field_name] = sanitize_hex_color($color_value);
                        } else {
                            $sanitized_data[$field_name] = '#000000';
                        }
                        break;

                    case 'nps':
                        // Validate NPS score (0-10)
                        $nps_value = absint($form_data[$field_name]);
                        if ($nps_value >= 0 && $nps_value <= 10) {
                            $sanitized_data[$field_name] = $nps_value;
                        } else {
                            $sanitized_data[$field_name] = 0;
                        }
                        break;

                    case 'richtext':
                        $max_length = $field['settings']['max_length'] ?? 0;
                        $sanitized_data[$field_name] = self::sanitize_richtext_field($form_data[$field_name], $max_length);
                        break;

                    case 'signature':
                        // Handle signature as base64 data URL
                        $signature_data = $form_data[$field_name];
                        if (!empty($signature_data) && preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $signature_data)) {
                            // Save signature to media library
                            $upload_result = $this->save_signature_to_media_library($signature_data, $form_id);
                            if (!empty($upload_result['url'])) {
                                $sanitized_data[$field_name] = esc_url_raw($upload_result['url']);
                            } else {
                                $sanitized_data[$field_name] = '';
                            }
                        } else {
                            $sanitized_data[$field_name] = '';
                        }
                        break;

                    case 'chained_select':
                        // Handle chained select as array of level values
                        if (is_array($form_data[$field_name])) {
                            $sanitized_data[$field_name] = [];
                            foreach ($form_data[$field_name] as $key => $val) {
                                $sanitized_data[$field_name][sanitize_key($key)] = sanitize_text_field($val);
                            }
                        } else {
                            $sanitized_data[$field_name] = [];
                        }
                        break;

                    // Default sanitization for text and other field types
                    default:
                        $sanitized_data[$field_name] = sanitize_text_field($form_data[$field_name]);
                        break;
                }
            }
        } else {
            // If we can't get the form structure, do basic sanitization on all fields
            foreach ($form_data as $key => $value) {
                if ($key === 'ht_form_id') {
                    $sanitized_data[$key] = absint($value);
                } else if (is_array($value)) {
                    $sanitized_data[$key] = array_map('sanitize_text_field', $value);
                } else {
                    $sanitized_data[$key] = sanitize_text_field($value);
                }
            }
        }
        return $sanitized_data;
    }

    /**
     * Sanitize a Rich Text (Quill) field value to a strict, Quill-scoped HTML allow-list.
     *
     * Shared by form submission and the public draft save/resume endpoints — both
     * accept attacker-controlled Rich Text HTML that later gets rendered back to a
     * browser, so both must run it through the same allow-list before persisting.
     *
     * @param string $content    Raw Rich Text HTML
     * @param int    $max_length Optional character cap (0 = no limit)
     * @return string Sanitized HTML
     */
    public static function sanitize_richtext_field($content, $max_length = 0) {
        if (!is_string($content) || $content === '') {
            return '';
        }

        // DOMDocument ships with PHP's near-universal ext-dom, but a handful of
        // minimal hosts build PHP without it. Rather than fatal on those, fall
        // back to plain text — safe (no markup at all survives), just not as
        // nice as formatted output.
        if (!class_exists('DOMDocument')) {
            $content = wp_strip_all_tags($content);
            if ($max_length > 0) {
                $content = mb_substr($content, 0, $max_length);
            }
            return $content;
        }

        // wp_kses() is a regex/state-machine tag splitter, not a real HTML
        // parser — it can be handed deliberately malformed markup (broken
        // attribute quoting, stray "<a>" fragments) that it leaves untouched
        // because it never recognizes new tag/attribute boundaries in it,
        // while a real browser parses the exact same bytes into a DOM that
        // *does* contain a disallowed attribute (e.g. onclick). Parsing with
        // libxml's HTML parser first means we sanitize the same tree a
        // browser would actually render, instead of a different one.
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(
            '<?xml encoding="utf-8" ?><div>' . $content . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();

        $root = $dom->getElementsByTagName('div')->item(0);
        if (!$root) {
            return '';
        }

        self::sanitize_richtext_dom_node($root);

        $content = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $content .= $dom->saveHTML($child);
        }

        // Validate max_length if set
        if ($max_length > 0) {
            $text_content = wp_strip_all_tags($content);
            if (mb_strlen($text_content) > $max_length) {
                // Truncate to max length by removing content from end
                // Note: This is a fallback; frontend should enforce this
                $content = mb_substr($content, 0, $max_length * 3); // Approximate HTML overhead
            }
        }

        return $content;
    }

    /**
     * Recursively enforce the Rich Text (Quill) tag/attribute allow-list on a
     * parsed DOM subtree in place. Tags not on the allow-list are unwrapped
     * (their children are kept, e.g. stray formatting); known-dangerous
     * container tags are dropped entirely, content included. Attributes not
     * explicitly allowed for a tag are stripped, and the ones kept (href,
     * class, style, target, rel) are further constrained to safe values —
     * never emitted as-is — so nothing surviving parsing can carry an event
     * handler or an unexpected token.
     *
     * @param \DOMNode $node Node whose children are sanitized
     * @return void
     */
    private static function sanitize_richtext_dom_node($node) {
        $allowed_tags = [
            'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'strike',
            'a', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4',
            'blockquote', 'pre', 'code', 'span', 'button',
        ];
        // Tags removed together with their content — never just unwrapped.
        $strip_entirely = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'form'];
        $allowed_attrs = [
            'a'          => ['href', 'target', 'rel', 'class'],
            'p'          => ['class', 'style'],
            'h1'         => ['class', 'style'],
            'h2'         => ['class', 'style'],
            'h3'         => ['class', 'style'],
            'h4'         => ['class', 'style'],
            'li'         => ['class'],
            'blockquote' => ['class'],
            'pre'        => ['class'],
            'code'       => ['class'],
            'span'       => ['class', 'style'],
        ];
        $allowed_classes = ['ql-align-center', 'ql-align-right', 'ql-align-justify', 'ql-indent-1', 'ql-indent-2', 'ql-indent-3', 'ql-indent-4', 'ql-indent-5', 'ql-indent-6', 'ql-indent-7', 'ql-indent-8', 'ql-code-block'];
        $allowed_rel_tokens = ['noopener', 'noreferrer', 'nofollow', 'ugc'];

        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE) {
                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE) {
                // Comments, processing instructions, CDATA, etc.
                $node->removeChild($child);
                continue;
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, $strip_entirely, true)) {
                $node->removeChild($child);
                continue;
            }

            if (!in_array($tag, $allowed_tags, true)) {
                // Unwrap: keep the (still-to-be-sanitized) children, drop the wrapper.
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            if ($child->hasAttributes()) {
                $allowed_for_tag = $allowed_attrs[$tag] ?? [];
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $name = strtolower($attr->nodeName);

                    if (!in_array($name, $allowed_for_tag, true)) {
                        $child->removeAttribute($attr->nodeName);
                        continue;
                    }

                    switch ($name) {
                        case 'href':
                            if (!preg_match('#^(https?://|mailto:|tel:|/)#i', $attr->nodeValue)) {
                                $child->removeAttribute('href');
                            }
                            break;

                        case 'target':
                            if ($attr->nodeValue !== '_blank') {
                                $child->removeAttribute('target');
                            }
                            break;

                        case 'rel':
                            $tokens = array_intersect(preg_split('/\s+/', $attr->nodeValue), $allowed_rel_tokens);
                            if (empty($tokens)) {
                                $child->removeAttribute('rel');
                            } else {
                                $child->setAttribute('rel', implode(' ', $tokens));
                            }
                            break;

                        case 'class':
                            $classes = array_intersect(preg_split('/\s+/', $attr->nodeValue), $allowed_classes);
                            if (empty($classes)) {
                                $child->removeAttribute('class');
                            } else {
                                $child->setAttribute('class', implode(' ', $classes));
                            }
                            break;

                        case 'style':
                            $safe_styles = [];
                            $style = $attr->nodeValue;

                            if (preg_match('/(?<![a-z-])color\s*:\s*([^;]+)/i', $style, $match)) {
                                $value = trim($match[1]);
                                if (preg_match('/^(rgb\s*\([^)]+\)|rgba\s*\([^)]+\)|#[a-fA-F0-9]{3,8}|[a-zA-Z]+)$/i', $value)) {
                                    $safe_styles[] = 'color: ' . $value;
                                }
                            }
                            if (preg_match('/background-color\s*:\s*([^;]+)/i', $style, $match)) {
                                $value = trim($match[1]);
                                if (preg_match('/^(rgb\s*\([^)]+\)|rgba\s*\([^)]+\)|#[a-fA-F0-9]{3,8}|[a-zA-Z]+)$/i', $value)) {
                                    $safe_styles[] = 'background-color: ' . $value;
                                }
                            }
                            if (preg_match('/text-align\s*:\s*(left|center|right|justify)/i', $style, $match)) {
                                $safe_styles[] = 'text-align: ' . strtolower($match[1]);
                            }

                            if (empty($safe_styles)) {
                                $child->removeAttribute('style');
                            } else {
                                $child->setAttribute('style', implode('; ', $safe_styles));
                            }
                            break;
                    }
                }
            }

            self::sanitize_richtext_dom_node($child);
        }
    }

    private function get_field_setting_value($settings, $type) {
        return array_reduce($settings, function($carry, $setting) use ($type) {
            return $setting['type'] === $type ? $setting['value'] : $carry;
        }, '');
    }

    /**
     * Save signature base64 data to WordPress media library
     *
     * @param string $base64_data Base64 encoded image data URL
     * @param int $form_id Form ID for generating filename
     * @return array Array with 'url' and 'file' keys, or empty array on failure
     */
    private function save_signature_to_media_library($base64_data, $form_id) {
        // Extract the base64 data
        $data = explode(',', $base64_data);
        if (count($data) !== 2) {
            return [];
        }

        // Decode the base64 data
        $decoded = base64_decode($data[1]);
        if (!$decoded) {
            return [];
        }

        // Generate unique filename with microtime for better uniqueness
        $filename = 'signature_' . absint($form_id) . '_' . str_replace('.', '', (string) microtime(true)) . '.png';

        // Use WordPress upload function
        $upload = wp_upload_bits($filename, null, $decoded);

        if (!empty($upload['error'])) {
            return [];
        }

        // Create attachment in media library
        $attachment = [
            'post_mime_type' => 'image/png',
            'post_title' => sanitize_file_name($filename),
            'post_status' => 'inherit',
        ];

        $attach_id = wp_insert_attachment($attachment, $upload['file']);

        if (!is_wp_error($attach_id)) {
            // Generate attachment metadata
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
            wp_update_attachment_metadata($attach_id, $attach_data);
        }

        return $upload;
    }

    /**
     * Validate form submission data against form configuration
     * 
     * @param array $form_data Submitted form data
     * @param array $form Form configuration
     * @param array|null $raw_data Submitted data before sanitize_data(), used for conditional logic
     * @return array Array of validation errors (field_name => error_message)
     */
    public function validate_data($form_data, $form, $raw_data = null) {
        $errors = [];
        $fields = $form['fields'] ?? [];
        // Conditions are evaluated on the values the browser saw, before sanitize_data()
        $condition_data = is_array($raw_data) ? $raw_data : $form_data;
        $known_names = array_values(array_filter(array_map(function ($f) { return $f['settings']['name_attribute'] ?? ''; }, $fields)));
        
        foreach ($fields as $field) {
            $field_name = $field['settings']['name_attribute'] ?? '';
            $field_label = $field['settings']['label'] ?? $field_name;
            $is_required = !empty($field['settings']['required']);

            // Upload limits apply whether or not the field is required or hidden
            if (in_array($field['type'], ['file_upload', 'image_upload'], true) && !empty($form_data[$field_name])) {
                $file_error = $this->validate_files($form_data[$field_name], $field, $form_data['ht_form_draft_key'] ?? null);
                if ($file_error) {
                    $errors[$field_name] = $file_error;
                    continue;
                }
            }
            
            // Skip if field is not required, or hidden by conditional logic (same rules as form.js)
            if (!$is_required || $this->is_hidden_by_condition($field, $condition_data, $known_names)) {
                continue;
            }

            // Rich Text required validation - strip HTML to check actual content
            if ($field['type'] === 'richtext' && $is_required) {
                $value = wp_strip_all_tags($form_data[$field_name] ?? '');
                if (empty(trim($value))) {
                    $errors[$field_name] = sprintf(
                        /* translators: %s: field label */
                        __('%s is required.', 'ht-contactform'),
                        $field_label
                    );
                    continue;
                }
            }

            // Signature required validation - check for valid signature data
            // After sanitization, signature is saved to media library and becomes a URL
            if ($field['type'] === 'signature' && $is_required) {
                $value = $form_data[$field_name] ?? '';
                // Accept either base64 data URL (pre-sanitization) or saved image URL (post-sanitization)
                $is_valid = !empty($value) && (
                    preg_match('/^data:image\/(png|jpeg|jpg);base64,/', $value) ||
                    filter_var($value, FILTER_VALIDATE_URL)
                );
                if (!$is_valid) {
                    $errors[$field_name] = sprintf(
                        /* translators: %s: field label */
                        __('%s is required.', 'ht-contactform'),
                        $field_label
                    );
                    continue;
                }
            }

            // Chained Select required validation - check if all levels have values
            if ($field['type'] === 'chained_select' && $is_required) {
                $values = $form_data[$field_name] ?? [];
                if (!is_array($values) || empty(array_filter($values))) {
                    $errors[$field_name] = sprintf(
                        /* translators: %s: field label */
                        __('%s is required.', 'ht-contactform'),
                        $field_label
                    );
                    continue;
                }
            }

            // Check required fields (generic - for other field types)
            if ($is_required && (!isset($form_data[$field_name]) || $form_data[$field_name] === '')) {
                $errors[$field_name] = sprintf(
                    /* translators: %s: field label */
                    __('%s is required.', 'ht-contactform'),
                    $field_label
                );
                continue;
            }
            
            // Validate email format
            if ($field['type'] === 'email' && !empty($form_data[$field_name])) {
                if (!is_email($form_data[$field_name])) {
                    $errors[$field_name] = sprintf(
                        /* translators: %s: field label */
                        __('%s must be a valid email address.', 'ht-contactform'),
                        $field_label
                    );
                }
            }

            // Validate repeater field
            if ($field['type'] === 'repeater') {
                $sub_fields = $field['settings']['sub_fields'] ?? [];

                // Check if repeater data exists
                $repeater_data = $form_data[$field_name] ?? [];

                if (!is_array($repeater_data)) {
                    $repeater_data = [];
                }

                // Validate sub-fields in each row
                foreach ($repeater_data as $row_index => $row_data) {
                    if (!is_array($row_data)) {
                        continue;
                    }

                    foreach ($sub_fields as $sub_field) {
                        $sub_field_name = $sub_field['settings']['name_attribute'] ?? $sub_field['id'];
                        $sub_field_label = $sub_field['settings']['label'] ?? $sub_field_name;
                        $sub_is_required = !empty($sub_field['settings']['required']);

                        // Check required sub-fields
                        if ($sub_is_required && (!isset($row_data[$sub_field_name]) || $row_data[$sub_field_name] === '')) {
                            $row_number = $row_index + 1;
                            $errors["{$field_name}[{$row_index}][{$sub_field_name}]"] = sprintf(
                                /* translators: 1: sub-field label, 2: row number */
                                __('%1$s is required in row %2$d.', 'ht-contactform'),
                                $sub_field_label,
                                $row_number
                            );
                        }

                        // Validate email format in sub-fields (if email_validation is enabled)
                        if ($sub_field['type'] === 'email' && !empty($row_data[$sub_field_name])) {
                            $email_validation_enabled = !empty($sub_field['settings']['email_validation']) || !empty($sub_field['email_validation']);
                            if ($email_validation_enabled && !is_email($row_data[$sub_field_name])) {
                                $row_number = $row_index + 1;
                                $errors["{$field_name}[{$row_index}][{$sub_field_name}]"] = sprintf(
                                    /* translators: 1: sub-field label, 2: row number */
                                    __('%1$s must be a valid email address in row %2$d.', 'ht-contactform'),
                                    $sub_field_label,
                                    $row_number
                                );
                            }
                        }
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Whether a field's conditional logic hides it for the submitted values.
     * Mirrors HTFormConditionalLogic in assets/js/form.js.
     *
     * @param array $field       Field config
     * @param array $data        Submitted values as the browser had them (before sanitize_data)
     * @param array $known_names name_attribute of every field in the form
     * @return bool
     */
    private function is_hidden_by_condition($field, $data, $known_names) {
        $settings = $field['settings'] ?? [];
        $conditions = $settings['conditional_logic'] ?? [];
        if (empty($settings['enable_condition']) || !is_array($conditions) || empty($conditions)) {
            return false;
        }

        // JS unary plus: '' is 0, non-numeric is NaN (every comparison with NaN is false)
        $num = function ($v) {
            $v = trim($v);
            return $v === '' ? 0.0 : (is_numeric($v) ? (float) $v : NAN);
        };

        $results = array_map(function ($condition) use ($data, $known_names, $num) {
            $name = (string) ($condition['field'] ?? '');
            // Sub-parts of name/address fields are addressed as "field[part]"
            $key = $name;
            $part = null;
            if (preg_match('/^([^\[\]]+)\[([^\[\]]+)\]$/', $name, $m)) {
                [, $key, $part] = $m;
            }
            // form.js finds no input for a missing (e.g. deleted) trigger field: condition false
            if ($key === '' || !in_array($key, $known_names, true)) {
                return false;
            }
            // Unchecked radios/checkboxes are not submitted; form.js sees them as ''
            $actual = $data[$key] ?? '';
            if ($part !== null) {
                $actual = is_array($actual) ? ($actual[$part] ?? '') : '';
            }
            if (is_array($actual)) {
                // Grouped values (whole name/address, repeater rows) have no single input in form.js
                if (array_values($actual) !== $actual || array_filter($actual, 'is_array')) {
                    return false;
                }
                $actual = implode(', ', array_map('strval', $actual));
            }
            $actual = (string) $actual;
            $expected = (string) ($condition['value'] ?? '');

            switch ($condition['operator'] ?? '') {
                case 'is':
                case '==':
                    return $actual === $expected;
                case 'is_not':
                case '!=':
                    return $actual !== $expected;
                case 'contains':
                    return strpos($actual, $expected) !== false;
                case 'does_not_contain':
                case 'doNotContains':
                    return strpos($actual, $expected) === false;
                case 'greater_than':
                case '>':
                    return $num($actual) > $num($expected);
                case 'less_than':
                case '<':
                    return $num($actual) < $num($expected);
                case '>=':
                    return $num($actual) >= $num($expected);
                case '<=':
                    return $num($actual) <= $num($expected);
                case 'startsWith':
                    return strpos($actual, $expected) === 0;
                case 'endsWith':
                    return $expected === '' || substr($actual, -strlen($expected)) === $expected;
                case 'test_regex':
                    // JS regex syntax; \x01 delimiter so "/" needs no escaping. Invalid pattern = no match, as in form.js
                    return @preg_match("\x01{$expected}\x01u", $actual) === 1;
                default:
                    return false;
            }
        }, $conditions);

        // Anything but 'any' matches all, as in form.js
        $visible = ($settings['conditional_match'] ?? 'all') === 'any'
            ? in_array(true, $results, true)
            : !in_array(false, $results, true);

        return !$visible;
    }

    /**
     * Check submitted files against the limits of their upload field
     *
     * The upload handler checks each file too, but a file ID can be submitted
     * to a different field than the one it was uploaded for.
     *
     * @param array|string $files     Submitted file values
     * @param array        $field     Upload field config
     * @param string|null  $draft_key Draft key for resumed forms
     * @return string Error message, or empty string if all files are allowed
     */
    private function validate_files($files, $field, $draft_key) {
        $files = array_filter((array) $files);
        $settings = $field['settings'];

        $max_files = absint($settings['max_files'] ?? 0);
        if ($max_files && count($files) > $max_files) {
            return !empty($settings['max_files_message'])
                ? $settings['max_files_message']
                : __('Too many files.', 'ht-contactform');
        }

        $upload_dir = wp_upload_dir();
        foreach ($files as $file_value) {
            $file_name = sanitize_file_name($this->extract_filename($file_value));
            $source_path = $this->find_file_source($file_name, $draft_key, $upload_dir);
            if ($source_path) {
                $error = FileManager::get_instance()->validate_for_field($source_path, $file_name, $field);
                if ($error) {
                    return $error;
                }
            }
        }
        return '';
    }

    /**
     * Handle file uploads
     *
     * @param array $form_data Form data
     * @param array $form Form configuration
     * @return array Array of uploaded files
     */
    public function handle_files_upload($form_data, $form) {
        $upload_dir = wp_upload_dir();

        // Get draft_key from form data if resuming a saved draft
        $draft_key = $form_data['ht_form_draft_key'] ?? null;

        foreach ($form['fields'] as $field) {
            if ($field['type'] === 'file_upload' || $field['type'] === 'image_upload') {
                $destination = $field['settings']['upload_location'] ?? 'ht_form_default';
                $field_name = $field['settings']['name_attribute'];

                if (isset($form_data[$field_name])) {
                    $files = $form_data[$field_name];
                    if (!empty($files)) {
                        foreach ($files as $key => $file_value) {
                            // Extract filename from URL if it's a full URL (from resumed draft)
                            $file_name = $this->extract_filename($file_value);
                            $file_name = sanitize_file_name($file_name);

                            // Find the file in temp or drafts folder
                            $source_path = $this->find_file_source($file_name, $draft_key, $upload_dir);

                            if ($source_path) {
                                $form_data[$field_name][$key] = $this->upload_file_from_path($source_path, $file_name, $destination);
                            } else {
                                $form_data[$field_name][$key] = '';
                            }
                        }
                    }
                }
            }
        }
        return $form_data;
    }

    /**
     * Extract filename from value (could be filename or URL)
     *
     * @param string $file_value File value (filename or URL)
     * @return string Extracted filename
     */
    private function extract_filename($file_value) {
        if (strpos($file_value, 'http://') === 0 || strpos($file_value, 'https://') === 0) {
            $parsed = wp_parse_url($file_value);
            return basename($parsed['path'] ?? $file_value);
        }
        return $file_value;
    }

    /**
     * Find file in temp or drafts folder
     *
     * @param string $file_name File name
     * @param string|null $draft_key Draft key for resumed forms
     * @param array $upload_dir WordPress upload directory info
     * @return string|null Full path to file or null if not found
     */
    private function find_file_source($file_name, $draft_key, $upload_dir) {
        // First check temp folder (new uploads)
        $temp_path = FileManager::get_instance()->get_temp_path($file_name);
        if (file_exists($temp_path)) {
            return $temp_path;
        }

        // Then check drafts folder (resumed files)
        if ($draft_key) {
            $draft_key = sanitize_file_name($draft_key);
            $draft_path = $upload_dir['basedir'] . '/ht_form/drafts/' . $draft_key . '/' . $file_name;
            if (file_exists($draft_path)) {
                return $draft_path;
            }
        }

        return null;
    }

    /**
     * Upload file to media library or default directory from a source path
     *
     * @param string $source_path Full path to source file
     * @param string $file_name File name with extension
     * @param string $destination Destination type (media_library or ht_form_default)
     * @return string|false URL of uploaded file or false on failure
     */
    public function upload_file_from_path($source_path, $file_name, $destination) {
        $upload_dir = wp_upload_dir();

        if ($destination === 'media_library') {
            // === ATTACH TO MEDIA LIBRARY ===
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';

            $file = [
                'name' => basename($file_name),
                'tmp_name' => $source_path,
                'type' => mime_content_type($source_path),
                'error' => 0,
                'size' => filesize($source_path),
            ];
            $attachment_id = media_handle_sideload($file, 0);
            if (is_wp_error($attachment_id)) {
                return $attachment_id->get_error_message();
            } else {
                @unlink($source_path);
                return wp_get_attachment_url($attachment_id);
            }
        } elseif ($destination === 'ht_form_default') {
            $dest_dir = $upload_dir['basedir'] . '/ht_form';
            if (!file_exists($dest_dir)) {
                wp_mkdir_p($dest_dir);
            }
            $unique_name = wp_unique_filename($dest_dir, $file_name);
            $file_path = "$dest_dir/$unique_name";
            if (rename($source_path, $file_path)) {
                // Return URL instead of file path
                return $upload_dir['baseurl'] . '/ht_form/' . $unique_name;
            }
        }
        return false;
    }

    /**
     * Upload file to media library or default directory (legacy method)
     *
     * @param string $file_name File name with extension
     * @param string $destination Destination directory
     * @return int|string Attachment ID or file path
     * @deprecated Use upload_file_from_path instead
     */
    public function upload_file($file_name, $destination) {
        $temp_file = FileManager::get_instance()->get_temp_path($file_name);
        return $this->upload_file_from_path($temp_file, $file_name, $destination);
    }

    /**
     * Process form actions (send email, store submission, etc.)
     * 
     * @param array $form_data Submitted form data
     * @param array $form Form configuration
     * @return int|WP_Error New entry ID, 0 when not stored, or the storage error
     */
    public function process_form_actions($form_data, $form) {
        $settings = $form['settings'] ?? [];
        $global = get_option('ht_form_global_settings', []);
        $meta = [
            'user_id'     => get_current_user_id(),
            'ip_address'  => !empty($global['miscellaneous']['disable_ip_logging']) ? '' : Helper::get_ip(),
            'browser'     => Helper::get_browser(),
            'device'      => Helper::get_device(),
            'created_at'  => current_time('mysql'),
            'updated_at'  => current_time('mysql')
        ];
        
        // Save first, then email, then the integrations hook. A failed save no
        // longer skips the email or integrations; it is returned afterwards.
        $entry_id = 0;
        $result = null;

        // Store submission in database if enabled
        if (!empty($settings->general['settings']['store_submissions'])) {
            $result = $this->store_submission($form_data, $meta);
            if (!is_wp_error($result)) {
                $entry_id = $result;
            }
        }

        // Send email notification if enabled
        if (!empty($settings->notification['settings']['enable_notification'])) {
            $mailer = Mailer::get_instance($form, $form_data, $meta);
            $mailer->send();
        }

        // Run action hook for third-party integrations. $entry_id is 0 when
        // the entry was not stored (storage disabled or the insert failed).
        do_action('ht_form/after_submission', $form, $form_data, $meta, $entry_id);

        return is_wp_error($result) ? $result : $entry_id;
    }

    /**
     * Store form submission in database
     * 
     * @param array $form_data Submitted form data
     * @param array $meta Entry metadata
     * @return int|WP_Error New entry ID or error
     */
    private function store_submission($form_data, $meta) {
        $result = $this->entries->create($form_data, $meta);
        if (is_wp_error($result)) {
            return $result;
        }
        
        return $result;
    }
}