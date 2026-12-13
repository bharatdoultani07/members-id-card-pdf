<?php
/**
 * Plugin Name: Custom Post ID Card PDF Generator
 * Description: Generates a downloadable 100mm x 145mm ID-card PDF from a Custom Post Type using the supplied HTML template.
 * Version: 1.2.0
 */

if (!defined('ABSPATH')) {
    exit;
}

$autoload = __DIR__ . '/mPdf/vendor/autoload.php';
if (!file_exists($autoload)) {
    add_action('admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>Custom Post ID Card PDF:</strong> mPDF is missing. Install mpdf/mpdf so vendor/autoload.php exists in this plugin folder.</p></div>';
    });
    return;
}
require_once $autoload;

class Custom_Post_ID_Card_PDF_Generator
{
    private const PDF_META = '_generated_id_card_pdf_path';
    private const TEMPLATE = 'templates/id-card.html';

    public function __construct()
    {
        // ACF and other post-meta callbacks generally save before this priority.
        add_action('save_post', [$this, 'on_save_post'], 30, 3);
        add_action('add_meta_boxes', [$this, 'register_metaboxes']);
        add_action('admin_post_download_id_card_pdf', [$this, 'download_pdf']);
    }

    /**
     * Map HTML placeholders to ACF field names / ordinary post-meta keys.
     * Change the right-hand values to match your actual field names.
     */
    private function field_map()
    {
        return [
            'validity'        => 'validity',
            'id_number'       => 'id_number',
            'name'            => 'name',
            'post'            => 'post',
            'state_district'  => 'state_district',
            'mobile'          => 'mobile',
            'proposer_name'   => 'proposer_name',
            'proposer_post'   => 'proposer_post',
            'photo_src'       => 'photo',
            'sign_left_src'   => 'sign_left_image',
            'sign_left_name'  => 'sign_left_name',
            'sign_left_post'  => 'sign_left_post',
            'sign_right_src'  => 'sign_right_image',
            'sign_right_name' => 'sign_right_name',
            'sign_right_post' => 'sign_right_post',
            'state_helpline'  => 'state_helpline',
        ];
    }

    private function is_supported_post_type($post_type)
    {
        $object = get_post_type_object($post_type);
        return $object && $object->public && !$object->_builtin;
    }

    public function on_save_post($post_id, $post, $update)
    {
        if (!$post || !$this->is_supported_post_type($post->post_type)) {
            return;
        }

        if (
            wp_is_post_revision($post_id) ||
            (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) ||
            $post->post_status !== 'publish' ||
            !current_user_can('edit_post', $post_id)
        ) {
            return;
        }

        $this->create_pdf($post_id);
    }

    private function get_field_value($field_name, $post_id)
    {
        if (function_exists('get_field')) {
            $value = get_field($field_name, $post_id);
            if ($value !== null && $value !== false && $value !== '') {
                return $value;
            }
        }

        return get_post_meta($post_id, $field_name, true);
    }

    private function path_to_file_uri($path)
    {
        $real = realpath($path);
        if (!$real) {
            return '';
        }

        // Build a file URI while preserving path separators.
        $normalized = str_replace(DIRECTORY_SEPARATOR, '/', $real);
        return 'file://' . (substr($normalized, 0, 1) === '/' ? '' : '/') .
            str_replace('%2F', '/', rawurlencode($normalized));
    }

    /**
     * Supports ACF image return formats: Image Array, Image ID, local URL.
     */
    private function image_file_uri($value)
    {
        $attachment_id = 0;

        if (is_numeric($value)) {
            $attachment_id = absint($value);
        } elseif (is_array($value)) {
            if (!empty($value['ID'])) {
                $attachment_id = absint($value['ID']);
            } elseif (!empty($value['id'])) {
                $attachment_id = absint($value['id']);
            } elseif (!empty($value['url'])) {
                $value = $value['url'];
            }
        }

        if ($attachment_id) {
            $path = get_attached_file($attachment_id);
            return ($path && is_file($path)) ? $this->path_to_file_uri($path) : '';
        }

        if (is_string($value) && filter_var($value, FILTER_VALIDATE_URL)) {
            $uploads = wp_upload_dir();
            $base_url = trailingslashit($uploads['baseurl']);

            if (strpos($value, $base_url) === 0) {
                $relative = rawurldecode(substr($value, strlen($base_url)));
                $path = trailingslashit($uploads['basedir']) . $relative;
                return is_file($path) ? $this->path_to_file_uri($path) : '';
            }
        }

        return '';
    }

    private function text_value($value)
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $parts[] = (string) $item;
                } elseif (is_array($item) && isset($item['label'])) {
                    $parts[] = (string) $item['label'];
                } elseif (is_array($item) && isset($item['post_title'])) {
                    $parts[] = (string) $item['post_title'];
                }
            }
            return implode(', ', $parts);
        }

        if (is_object($value)) {
            return '';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private function create_pdf($post_id)
    {
        $template_path = __DIR__ . '/' . self::TEMPLATE;
        if (!is_readable($template_path)) {
            error_log('ID Card PDF: Template not found: ' . $template_path);
            return;
        }

        $html = file_get_contents($template_path);
        if ($html === false) {
            return;
        }

        $post = get_post($post_id);

        // WordPress-derived defaults; mapped fields override them only when populated.
        $values = [
            'issue_date'       => get_the_date('d-m-Y', $post_id),
            'id_number'        => (string) $post_id,
            'name'             => get_the_title($post_id),
            'photo_src'        => '',
            'sign_left_src'    => '',
            'sign_right_src'   => '',
        ];

        foreach ($this->field_map() as $placeholder => $field_name) {
            $raw = $this->get_field_value($field_name, $post_id);

            if ($raw === null || $raw === false || $raw === '') {
                continue; // Preserve defaults such as post title and post ID.
            }

            if (in_array($placeholder, ['photo_src', 'sign_left_src', 'sign_right_src'], true)) {
                $values[$placeholder] = $this->image_file_uri($raw);
            } else {
                $values[$placeholder] = $this->text_value($raw);
            }
        }

        // If the ACF photo field is empty, use the WordPress Featured Image.
        if (empty($values['photo_src']) && has_post_thumbnail($post_id)) {
            $values['photo_src'] = $this->image_file_uri(get_post_thumbnail_id($post_id));
        }

        // Convert relative asset references in the supplied HTML to local file URIs.
        $assets = [
            'assets/card-template.jpg' => __DIR__ . '/assets/card-template.jpg',
            'assets/seal.png' => __DIR__ . '/assets/seal.png',
            'assets/fonts/Hind-Regular.ttf' => __DIR__ . '/assets/fonts/Hind-Regular.ttf',
            'assets/fonts/Hind-Bold.ttf' => __DIR__ . '/assets/fonts/Hind-Bold.ttf',
        ];

        foreach ($assets as $relative => $absolute) {
            if (is_file($absolute)) {
                $uri = $this->path_to_file_uri($absolute);
                $html = str_replace($relative, esc_attr($uri), $html);
            }
        }

        // The supplied Chrome-only style is not needed by mPDF.
        $html = preg_replace('/<style id="chrome-only">.*?<\/style>/si', '', $html);

        // Remove the seal element if the optional seal artwork was not uploaded.
        if (!is_file(__DIR__ . '/assets/seal.png')) {
            $html = preg_replace('/<div class="photo-seal">.*?<\/div>/si', '', $html);
        }

        // Escape text values; image values are local file:// URIs.
        foreach ($values as $key => $value) {
            $replacement = in_array($key, ['photo_src', 'sign_left_src', 'sign_right_src'], true)
                ? esc_attr($value)
                : esc_html($value);

            $html = str_replace('{{' . $key . '}}', $replacement, $html);
        }

        // Do not print unresolved tokens.
        $html = preg_replace('/\{\{[a-zA-Z0-9_]+\}\}/', '', $html);

        if (!class_exists('\Mpdf\Mpdf')) {
            error_log('ID Card PDF: mPDF class not available.');
            return;
        }

        $upload = wp_upload_dir();
        $temp_dir = trailingslashit($upload['basedir']) . 'mpdf-temp';
        $output_dir = trailingslashit($upload['basedir']) . 'generated-id-cards';

        if (!wp_mkdir_p($temp_dir) || !wp_mkdir_p($output_dir)) {
            error_log('ID Card PDF: Could not create PDF/temp directory.');
            return;
        }

        try {
            $defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
            $fontDirs = $defaultConfig['fontDir'];

            $defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
            $fontData = $defaultFontConfig['fontdata'];

            $config = [
                'mode' => 'utf-8',
                'format' => [100, 145], // millimetres: exact ID card size
                'margin_left' => 0,
                'margin_right' => 0,
                'margin_top' => 0,
                'margin_bottom' => 0,
                'margin_header' => 0,
                'margin_footer' => 0,
                'tempDir' => $temp_dir,
                'fontDir' => array_merge($fontDirs, [__DIR__ . '/assets/fonts']),
                'fontdata' => $fontData + [
                    'hind' => [
                        'R' => 'Hind-Regular.ttf',
                        'B' => 'Hind-Bold.ttf',
                    ],
                ],
                'default_font' => 'hind',
            ];

            $mpdf = new \Mpdf\Mpdf($config);
            $mpdf->SetTitle('ID Card - ' . get_the_title($post_id));
            $mpdf->WriteHTML($html);

            $filename = 'id-card-' . absint($post_id) . '.pdf';
            $filepath = trailingslashit($output_dir) . $filename;

            $mpdf->Output($filepath, \Mpdf\Output\Destination::FILE);

            if (is_file($filepath)) {
                update_post_meta($post_id, self::PDF_META, $filepath);
                update_post_meta($post_id, '_generated_id_card_pdf_updated', current_time('mysql'));
            }
        } catch (\Throwable $e) {
            error_log('ID Card PDF generation failed for post ' . $post_id . ': ' . $e->getMessage());
        }
    }

    public function register_metaboxes()
    {
        $post_types = get_post_types(['public' => true, '_builtin' => false], 'names');

        foreach ($post_types as $post_type) {
            add_meta_box(
                'generated_id_card_pdf',
                'ID Card PDF',
                [$this, 'render_metabox'],
                $post_type,
                'side',
                'high'
            );
        }
    }

    public function render_metabox($post)
    {
        if ($post->post_status !== 'publish') {
            echo '<p>Publish this record to generate its ID card PDF.</p>';
            return;
        }

        $filepath = get_post_meta($post->ID, self::PDF_META, true);

        if (!$filepath || !is_file($filepath)) {
            echo '<p>PDF has not been generated yet. Click Update to try again.</p>';
            return;
        }

        $url = wp_nonce_url(
            admin_url('admin-post.php?action=download_id_card_pdf&post_id=' . absint($post->ID)),
            'download_id_card_pdf_' . absint($post->ID)
        );

        echo '<p>PDF generated successfully.</p>';
        echo '<p><a class="button button-primary" href="' . esc_url($url) . '">Download ID Card PDF</a></p>';

        $updated = get_post_meta($post->ID, '_generated_id_card_pdf_updated', true);
        if ($updated) {
            echo '<p><small>Last generated: ' . esc_html($updated) . '</small></p>';
        }
    }

    public function download_pdf()
    {
        $post_id = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;

        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_die('You are not allowed to download this PDF.');
        }

        check_admin_referer('download_id_card_pdf_' . $post_id);

        $filepath = get_post_meta($post_id, self::PDF_META, true);
        $upload = wp_upload_dir();
        $allowed_dir = realpath(trailingslashit($upload['basedir']) . 'generated-id-cards');
        $real_file = $filepath ? realpath($filepath) : false;

        if (
            !$allowed_dir ||
            !$real_file ||
            strpos($real_file, $allowed_dir . DIRECTORY_SEPARATOR) !== 0 ||
            !is_file($real_file)
        ) {
            wp_die('PDF file not found. Please update the post to regenerate it.');
        }

        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . basename($real_file) . '"');
        header('Content-Length: ' . filesize($real_file));
        readfile($real_file);
        exit;
    }
}

new Custom_Post_ID_Card_PDF_Generator();
