<?php
namespace HTContactForm;

use HTContactForm\Services\FileManager;
use HTContactFormAdmin\Includes\Models\Form;

/**
 * Ajax class
 * Handles AJAX requests for the plugin
 */
class Ajax {
    /**
     * Singleton instance
     *
     * @var object
     */
    private static $instance = null;

    /**
     * FileManager instance
     * 
     * @var FileManager
     */
    private $file_manager;
    
    /**
     * Get instance of this class
     *
     * @return object
     */
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Constructor
     */
    public function __construct() {
        $this->file_manager = FileManager::get_instance();
        /**
         * Temporary file handlers
         */

        // Upload handler for temporary files
        add_action('wp_ajax_ht_form_temp_file_upload', [$this, 'temp_file_upload']);
        add_action('wp_ajax_nopriv_ht_form_temp_file_upload', [$this, 'temp_file_upload']);
        // Delete handler for temporary files
        add_action('wp_ajax_ht_form_temp_file_delete', [$this, 'temp_file_delete']);
        add_action('wp_ajax_nopriv_ht_form_temp_file_delete', [$this, 'temp_file_delete']);
    }
    
    /**
     * Handle Upload Temporary File on AJAX
     */
    public function temp_file_upload() {
        check_ajax_referer('ht_form_ajax_nonce', '_wpnonce');

        // Check if file is present
        if (!isset($_FILES['ht_form_file'])) {
            wp_send_json_error('No file uploaded.');
        }

        $form_id = isset($_POST['form_id']) ? absint($_POST['form_id']) : 0;
        $field_name = isset($_POST['field_name']) ? sanitize_text_field(wp_unslash($_POST['field_name'])) : '';
        $field = $this->get_upload_field($form_id, $field_name);
        if (!$field) {
            wp_send_json_error(__('Upload field not found. Please refresh the page and try again.', 'ht-contactform'));
        }

        return $this->file_manager->temp_file_upload($_FILES['ht_form_file'], $field);
    }

    /**
     * Find an upload field in a form by its name attribute
     *
     * @param int    $form_id    Form ID
     * @param string $field_name Field name attribute
     * @return array|null Field config
     */
    private function get_upload_field($form_id, $field_name) {
        $form = $form_id ? Form::get_instance()->get($form_id) : null;
        if (!is_array($form) || $field_name === '') {
            return null;
        }
        foreach ((array) $form['fields'] as $field) {
            if (in_array($field['type'] ?? '', ['file_upload', 'image_upload'], true)
                && ($field['settings']['name_attribute'] ?? '') === $field_name) {
                return $field;
            }
        }
        return null;
    }

    /**
     * Handle Delete Temporary File on AJAX
     */
    public function temp_file_delete() {
        check_ajax_referer('ht_form_ajax_nonce', '_wpnonce');
    
        $file_id = isset($_POST['ht_form_file_id']) ? sanitize_file_name(wp_unslash($_POST['ht_form_file_id'])) : '';
        if (!$file_id) {
            wp_send_json_error('No file ID provided');
        }
        if ($this->file_manager->temp_file_delete($file_id)) {
            wp_send_json_success();
        } else {
            wp_send_json_error('Failed to delete file');
        }
    }

}