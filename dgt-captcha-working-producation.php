<?php
/**
 * Plugin Name: DGT Strict Image CAPTCHA (CF7 Only, Audit-Compliant)
 * Plugin URI: https://yourwebsite.com
 * Description: 6-char, case-sensitive, image CAPTCHA for Contact Form 7 only. Server-side generation & validation; refresh button; new image after each failure.
 * Version: 1.0.0
 * Author: Netoyed
 * License: GPL v2 or later
 * Text Domain: dgt-captcha
 * 
 * This plugin creates a secure CAPTCHA system specifically for Contact Form 7
 * with server-side validation and image generation.
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit('Direct access not permitted.');
}

/**
 * Main plugin class
 */
class DGT_Captcha_Plugin {
    
    private static $instance = null;
    
    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->init_hooks();
    }
    
    /**
     * Initialize WordPress hooks
     */
    private function init_hooks() {
        // Start session early
        add_action('init', array($this, 'start_session'), 1);
        
        // AJAX handlers for CAPTCHA image and refresh
        add_action('wp_ajax_nopriv_dgtc_img', array($this, 'output_image'));
        add_action('wp_ajax_dgtc_img', array($this, 'output_image'));
        add_action('wp_ajax_nopriv_dgtc_reset', array($this, 'reset_captcha'));
        add_action('wp_ajax_dgtc_reset', array($this, 'reset_captcha'));
        
        // Contact Form 7 integration
        add_action('wpcf7_init', array($this, 'register_cf7_tag'));
        add_filter('wpcf7_validate_dgtcaptcha', array($this, 'validate_captcha'), 10, 2);
        add_filter('wpcf7_validate_dgtcaptcha*', array($this, 'validate_captcha'), 10, 2);
        
        // Enqueue scripts
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
    }
    
    /**
     * Start PHP session if not already started
     */
    public function start_session() {
        if (!session_id()) {
            session_start();
        }
    }
    
    /**
     * Generate a new CAPTCHA code
     */
    public function generate_code($length = 6) {
        // Exclude confusing characters: 0, O, 1, l, I
        $characters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $code = '';
        
        for ($i = 0; $i < $length; $i++) {
            $code .= $characters[random_int(0, strlen($characters) - 1)];
        }
        
        // Store in session with timestamp
        $_SESSION['dgtc_code'] = $code;
        $_SESSION['dgtc_time'] = time();
        $_SESSION['dgtc_attempts'] = isset($_SESSION['dgtc_attempts']) ? $_SESSION['dgtc_attempts'] + 1 : 1;
        
        return $code;
    }
    
    /**
     * Get current CAPTCHA code or generate new one
     */
    public function get_captcha_code() {
        // Generate new code if none exists or if it's too old (15 minutes)
        if (empty($_SESSION['dgtc_code']) || 
            empty($_SESSION['dgtc_time']) || 
            (time() - $_SESSION['dgtc_time']) > 900) {
            return $this->generate_code();
        }
        
        return $_SESSION['dgtc_code'];
    }
    
    /**
     * Output CAPTCHA image
     */
    public function output_image() {
        // Check if GD extension is available
        if (!function_exists('imagecreatetruecolor')) {
            status_header(500);
            echo 'GD extension not available';
            wp_die();
        }
        
        $code = $this->get_captcha_code();
        
        // Set headers
        header('Content-Type: image/png');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        // Image dimensions
        $width = 180;
        $height = 60;
        
        // Create image
        $image = imagecreatetruecolor($width, $height);
        
        // Colors
        $background = imagecolorallocate($image, 245, 247, 250);
        $text_color = imagecolorallocate($image, 40, 40, 40);
        
        // Fill background
        imagefilledrectangle($image, 0, 0, $width, $height, $background);
        
        // Add noise (dots)
        for ($i = 0; $i < 100; $i++) {
            $noise_color = imagecolorallocate($image, rand(180, 220), rand(180, 220), rand(180, 220));
            imagesetpixel($image, rand(0, $width - 1), rand(0, $height - 1), $noise_color);
        }
        
        // Add lines
        for ($i = 0; $i < 5; $i++) {
            $line_color = imagecolorallocate($image, rand(120, 180), rand(120, 180), rand(120, 180));
            imageline($image, rand(0, $width / 2), rand(0, $height), 
                     rand($width / 2, $width), rand(0, $height), $line_color);
        }
        
        // Add text with some spacing and slight randomization
        $font_size = 5;
        $x_start = 15;
        $y = 22;
        
        for ($i = 0; $i < strlen($code); $i++) {
            $x = $x_start + ($i * 25) + rand(-3, 3);
            $y_offset = $y + rand(-5, 5);
            imagestring($image, $font_size, $x, $y_offset, $code[$i], $text_color);
        }
        
        // Output and clean up
        imagepng($image);
        imagedestroy($image);
        wp_die();
    }
    
    /**
     * Reset CAPTCHA (generate new code)
     */
    public function reset_captcha() {
        $this->generate_code();
        status_header(204); // No Content
        wp_die();
    }
    
    /**
     * Register Contact Form 7 tag
     */
    public function register_cf7_tag() {
        if (!function_exists('wpcf7_add_form_tag')) {
            return;
        }
        
        wpcf7_add_form_tag(
            array('dgtcaptcha', 'dgtcaptcha*'),
            array($this, 'render_cf7_field'),
            array('name-attr' => true)
        );
    }
    
    /**
     * Render Contact Form 7 field
     */
    public function render_cf7_field($tag) {
        $name = $tag->name ? $tag->name : 'dgtc_answer';
        $required = $tag->is_required();
        $required_attr = $required ? ' aria-required="true" required' : '';
        
        // Generate unique ID for this instance
        $unique_id = 'dgtc_' . uniqid();
        
        // Get image URL with cache buster
        $image_url = admin_url('admin-ajax.php') . '?action=dgtc_img&_=' . time();
        
        $html = sprintf(
            '<span class="wpcf7-form-control-wrap %s">
                <div id="%s" class="dgtc-captcha-wrapper" style="margin: 10px 0;">
                    <div class="dgtc-image-container" style="display: flex; gap: 10px; align-items: center; margin-bottom: 8px;">
                        <img class="dgtc-image" src="%s" alt="CAPTCHA Image" 
                             style="display: block; border: 2px solid #ddd; height: 60px; width: 180px; border-radius: 4px;" />
                        <button type="button" class="dgtc-refresh-btn" 
                                style="height: 40px; padding: 0 12px; border: 1px solid #ccc; background: #f7f7f7; cursor: pointer; border-radius: 4px; font-size: 14px;"
                                aria-label="Refresh CAPTCHA">
                            🔄 Refresh
                        </button>
                    </div>
                    <input type="text" 
                           name="%s" 
                           value="" 
                           size="40" 
                           autocomplete="off" 
                           placeholder="Enter the characters shown above"
                           style="width: 100%%; padding: 8px; border: 1px solid #ddd; border-radius: 4px;"
                           %s />
                    <div class="dgtc-loading" style="display: none; color: #666; font-size: 12px; margin-top: 4px;">
                        Loading new CAPTCHA...
                    </div>
                </div>
            </span>',
            esc_attr($name),
            esc_attr($unique_id),
            esc_url($image_url),
            esc_attr($name),
            $required_attr
        );
        
        return $html;
    }
    
    /**
     * Enqueue JavaScript for CAPTCHA refresh functionality
     */
    public function enqueue_scripts() {
        if (!is_admin()) {
            wp_add_inline_script('jquery', $this->get_captcha_js());
        }
    }
    
    /**
     * Get CAPTCHA JavaScript code
     */
    private function get_captcha_js() {
        $ajax_url = admin_url('admin-ajax.php');
        
        return "
        jQuery(document).ready(function($) {
            // Handle CAPTCHA refresh for all instances
            $(document).on('click', '.dgtc-refresh-btn', function(e) {
                e.preventDefault();
                
                var btn = $(this);
                var wrapper = btn.closest('.dgtc-captcha-wrapper');
                var img = wrapper.find('.dgtc-image');
                var loading = wrapper.find('.dgtc-loading');
                
                // Show loading state
                btn.prop('disabled', true).text('Loading...');
                loading.show();
                
                // Reset CAPTCHA
                $.post('{$ajax_url}', {
                    action: 'dgtc_reset'
                }).always(function() {
                    // Update image with new timestamp
                    var newSrc = '{$ajax_url}?action=dgtc_img&_=' + Date.now();
                    img.attr('src', newSrc);
                    
                    // Reset button state
                    btn.prop('disabled', false).html('🔄 Refresh');
                    loading.hide();
                });
            });
            
            // Auto-refresh CAPTCHA on form validation error
            $('.wpcf7-form').on('wpcf7invalid wpcf7spam wpcf7mailfailed', function() {
                setTimeout(function() {
                    $('.dgtc-image').each(function() {
                        var newSrc = '{$ajax_url}?action=dgtc_img&_=' + Date.now();
                        $(this).attr('src', newSrc);
                    });
                }, 500);
            });
        });
        ";
    }
    
    /**
     * Validate CAPTCHA submission
     */
    public function validate_captcha($result, $tag) {
        $name = $tag->name ? $tag->name : 'dgtc_answer';
        $posted_value = isset($_POST[$name]) ? trim((string)$_POST[$name]) : '';
        
        // Check if field is required and empty
        if ($tag->is_required() && $posted_value === '') {
            $this->generate_code(); // Generate new code for next attempt
            $result->invalidate($tag, 'Please enter the CAPTCHA code.');
            return $result;
        }
        
        // If value is provided, validate it
        if ($posted_value !== '') {
            $session_code = isset($_SESSION['dgtc_code']) ? $_SESSION['dgtc_code'] : '';
            
            // Check if session code exists and matches (case-sensitive)
            if (empty($session_code) || !hash_equals($session_code, $posted_value)) {
                $this->generate_code(); // Generate new code for next attempt
                $result->invalidate($tag, 'CAPTCHA code is incorrect. Please try again with the new image.');
                return $result;
            }
            
            // Success - clear the session code (one-time use)
            unset($_SESSION['dgtc_code'], $_SESSION['dgtc_time']);
        }
        
        return $result;
    }
}

// Initialize the plugin
function dgt_captcha_init() {
    return DGT_Captcha_Plugin::getInstance();
}

// Start the plugin
add_action('plugins_loaded', 'dgt_captcha_init');

// Activation hook
register_activation_hook(__FILE__, function() {
    // Check if GD extension is available
    if (!extension_loaded('gd')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die('This plugin requires the GD extension to be installed and enabled.');
    }
});

// Deactivation hook - clean up sessions
register_deactivation_hook(__FILE__, function() {
    // Clean up any remaining session data
    if (session_id()) {
        unset($_SESSION['dgtc_code'], $_SESSION['dgtc_time'], $_SESSION['dgtc_attempts']);
    }
});