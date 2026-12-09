<?php
/**
 * Plugin Name: Bóveda – Buzón de prospectos
 * Description: Envía cada formulario de WPForms (también la versión gratuita) al buzón de Ventas de la Bóveda, donde se cifra al recibirlo y lo asigna un supervisor.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Bóveda
 * License: GPL-2.0-or-later
 * Text Domain: boveda-buzon
 */

if (! defined('ABSPATH')) {
    exit;
}

const BOVEDA_BUZON_OPT = 'boveda_buzon';

function boveda_buzon_opts(): array
{
    return wp_parse_args(get_option(BOVEDA_BUZON_OPT, []), ['url' => '', 'token' => '', 'formularios' => '', 'ultimo' => null]);
}

/* ───────── envío de cada formulario ───────── */

add_action('wpforms_process_complete', 'boveda_buzon_enviar', 20, 4);

function boveda_buzon_enviar($fields, $entry, $form_data, $entry_id): void
{
    $o = boveda_buzon_opts();
    if ($o['url'] === '' || $o['token'] === '') {
        return;
    }
    $form_id = (int) ($form_data['id'] ?? 0);
    $ids = array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $o['formularios'])));
    if ($ids && ! in_array($form_id, $ids, true)) {
        return;
    }

    // tipos que no son datos de la persona (o que no deben viajar, como archivos adjuntos)
    $omitir = ['html', 'divider', 'pagebreak', 'captcha', 'file-upload', 'content', 'layout', 'entry-preview'];
    $campos = [];
    foreach ((array) $fields as $f) {
        $tipo = (string) ($f['type'] ?? '');
        if (in_array($tipo, $omitir, true)) {
            continue;
        }
        $campos[] = [
            'etiqueta' => wp_strip_all_tags((string) ($f['name'] ?? '')),
            'tipo' => $tipo,
            'valor' => is_array($f['value'] ?? null) ? array_values($f['value']) : (string) ($f['value'] ?? ''),
        ];
    }
    if (! $campos) {
        return;
    }

    $res = wp_remote_post($o['url'], [
        'timeout' => 8,
        'headers' => ['Authorization' => 'Bearer '.$o['token'], 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
        'body' => wp_json_encode([
            'uuid' => wp_generate_uuid4(),
            'formulario' => (string) ($form_data['settings']['form_title'] ?? ('Formulario '.$form_id)),
            'pagina' => esc_url_raw((string) (wp_get_referer() ?: home_url('/'))),
            'campos' => $campos,
        ]),
    ]);

    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $ok = $code >= 200 && $code < 300;
    $o['ultimo'] = [
        'fecha' => current_time('mysql'),
        'ok' => $ok,
        'detalle' => $ok ? 'Entregado' : (is_wp_error($res) ? $res->get_error_message() : "HTTP {$code}: ".wp_strip_all_tags(substr((string) wp_remote_retrieve_body($res), 0, 300))),
        'formulario' => $form_id,
    ];
    update_option(BOVEDA_BUZON_OPT, $o, false);
    if (! $ok) {
        // aviso al administrador del sitio, sin los datos de la persona
        wp_mail(get_option('admin_email'), 'Bóveda: un formulario no se pudo entregar al buzón', "El formulario {$form_id} se envió en el sitio, pero no llegó a la Bóveda.\nDetalle: {$o['ultimo']['detalle']}\nRevisa Ajustes → Bóveda (buzón).");
    }
}

/* ───────── ajustes (Ajustes → Bóveda (buzón)) ───────── */

add_action('admin_menu', function () {
    add_options_page('Bóveda (buzón)', 'Bóveda (buzón)', 'manage_options', 'boveda-buzon', 'boveda_buzon_pagina');
});

add_action('admin_post_boveda_buzon_guardar', function () {
    if (! current_user_can('manage_options')) {
        wp_die('Sin permiso.');
    }
    check_admin_referer('boveda_buzon_guardar');
    $o = boveda_buzon_opts();
    $o['url'] = esc_url_raw(trim((string) wp_unslash($_POST['url'] ?? '')));
    $token = trim((string) wp_unslash($_POST['token'] ?? ''));
    if ($token !== '') {
        $o['token'] = sanitize_text_field($token);   // vacío = conservar la actual
    }
    $o['formularios'] = sanitize_text_field((string) wp_unslash($_POST['formularios'] ?? ''));
    update_option(BOVEDA_BUZON_OPT, $o, false);
    wp_safe_redirect(add_query_arg(['page' => 'boveda-buzon', 'guardado' => 1], admin_url('options-general.php')));
    exit;
});

add_action('admin_post_boveda_buzon_probar', function () {
    if (! current_user_can('manage_options')) {
        wp_die('Sin permiso.');
    }
    check_admin_referer('boveda_buzon_probar');
    $o = boveda_buzon_opts();
    $res = wp_remote_get($o['url'], ['timeout' => 8, 'headers' => ['Authorization' => 'Bearer '.$o['token'], 'Accept' => 'application/json']]);
    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    $body = is_wp_error($res) ? [] : (array) json_decode((string) wp_remote_retrieve_body($res), true);
    if ($code === 200) {
        $msg = 'Conexión correcta con «'.($body['sitio'] ?? '').'».'.(empty($body['supervisores']) ? ' Atención: la Bóveda aún no tiene supervisores de Ventas; los envíos fallarán hasta que haya uno.' : '');
    } elseif ($code === 401) {
        $msg = 'La llave de conexión no es válida para esta dirección.';
    } elseif ($code === 404) {
        $msg = 'La dirección no corresponde a un sitio registrado en la Bóveda.';
    } else {
        $msg = 'No se pudo conectar: '.(is_wp_error($res) ? $res->get_error_message() : "HTTP {$code}");
    }
    set_transient('boveda_buzon_prueba', ['ok' => $code === 200, 'msg' => $msg], 60);
    wp_safe_redirect(add_query_arg(['page' => 'boveda-buzon'], admin_url('options-general.php')));
    exit;
});

function boveda_buzon_pagina(): void
{
    if (! current_user_can('manage_options')) {
        return;
    }
    $o = boveda_buzon_opts();
    $prueba = get_transient('boveda_buzon_prueba');
    delete_transient('boveda_buzon_prueba');
    ?>
    <div class="wrap">
        <h1>Bóveda – Buzón de prospectos</h1>
        <p>Cada vez que alguien envía un formulario de WPForms, sus datos se mandan al buzón de Ventas de la Bóveda, donde se cifran al llegar y un supervisor los asigna. Los datos de la dirección y la llave se obtienen en la Bóveda con <code>php artisan buzon:sitios --token=CLAVE</code>.</p>
        <?php if (! empty($_GET['guardado'])) : ?><div class="notice notice-success"><p>Ajustes guardados.</p></div><?php endif; ?>
        <?php if ($prueba) : ?><div class="notice notice-<?php echo $prueba['ok'] ? 'success' : 'error'; ?>"><p><?php echo esc_html($prueba['msg']); ?></p></div><?php endif; ?>
        <?php if (! function_exists('wpforms')) : ?><div class="notice notice-warning"><p>WPForms no está activo: el plugin no enviará nada hasta que lo esté.</p></div><?php endif; ?>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="boveda_buzon_guardar">
            <?php wp_nonce_field('boveda_buzon_guardar'); ?>
            <table class="form-table" role="presentation">
                <tr><th scope="row"><label for="bb-url">Dirección del buzón</label></th>
                    <td><input id="bb-url" name="url" type="url" class="regular-text code" value="<?php echo esc_attr($o['url']); ?>" placeholder="https://boveda.ejemplo.cl/api/buzon/sitio" required></td></tr>
                <tr><th scope="row"><label for="bb-token">Llave de conexión</label></th>
                    <td><input id="bb-token" name="token" type="password" class="regular-text code" autocomplete="off" placeholder="<?php echo $o['token'] ? 'Guardada (escribe una nueva para cambiarla)' : 'bvd_…'; ?>">
                    <p class="description">Se guarda en este sitio; solo sirve para entregar formularios al buzón.</p></td></tr>
                <tr><th scope="row"><label for="bb-forms">Formularios a enviar</label></th>
                    <td><input id="bb-forms" name="formularios" type="text" class="regular-text" value="<?php echo esc_attr($o['formularios']); ?>" placeholder="Vacío = todos. Ej.: 12, 45">
                    <p class="description">ID de los formularios de WPForms (columna "Shortcode": <code>[wpforms id="12"]</code>).</p></td></tr>
            </table>
            <?php submit_button('Guardar'); ?>
        </form>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="boveda_buzon_probar">
            <?php wp_nonce_field('boveda_buzon_probar'); ?>
            <?php submit_button('Probar conexión', 'secondary', 'probar', false, $o['url'] && $o['token'] ? [] : ['disabled' => 'disabled']); ?>
        </form>

        <h2>Último envío</h2>
        <?php if ($o['ultimo']) : ?>
            <p><?php echo esc_html($o['ultimo']['fecha']); ?> · formulario <?php echo (int) $o['ultimo']['formulario']; ?> · <strong><?php echo $o['ultimo']['ok'] ? 'Entregado' : 'No entregado'; ?></strong><?php echo $o['ultimo']['ok'] ? '' : ': '.esc_html($o['ultimo']['detalle']); ?></p>
        <?php else : ?><p>Aún no hay envíos.</p><?php endif; ?>

        <h2>Cómo nombrar los campos</h2>
        <p>La Bóveda reconoce los campos por su etiqueta. Recomendadas: <em>Nombre</em>, <em>Institución</em> (o Colegio, Empresa), <em>Cargo</em>, <em>País</em>, <em>Correo</em>, <em>WhatsApp</em> o <em>Teléfono</em>, <em>Interés</em>, <em>Mensaje</em>, <em>¿Cómo prefieres que te contactemos?</em> (Correo / WhatsApp / Llamada) y una casilla <em>Acepto la política de privacidad…</em> (o el campo "Acuerdo GDPR"). Lo que no reconoce se agrega al mensaje.</p>
    </div>
    <?php
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="'.esc_url(admin_url('options-general.php?page=boveda-buzon')).'">Ajustes</a>');

    return $links;
});
