<?php

declare(strict_types=1);

/** Carrega i compara els partits locals mapejats amb l'agenda oficial FECAPA. */
function clubmanager_actualitzador_comparar(): array
{
    global $wpdb;

    $rutaConfiguracio = dirname(__DIR__) . '/config.php';
    if (!is_file($rutaConfiguracio)) {
        throw new RuntimeException('No s’ha trobat la configuració local del club.');
    }
    $configuracio = require $rutaConfiguracio;
    if (empty($configuracio['temporada_id']) || empty($configuracio['club'])) {
        throw new RuntimeException('Falten club o temporada_id a la configuració local.');
    }
    if (!isset($wpdb) || !is_object($wpdb)) {
        throw new RuntimeException('Aquesta eina s’ha d’executar dins de WordPress.');
    }

    $client = new ClientAgenda((int) $configuracio['temporada_id']);
    $agenda = $client->obtenirPartits();
    $idClub = $client->identificarIdClub($agenda, (string) $configuracio['club']);
    $temporada = $wpdb->get_row($wpdb->prepare(
        'SELECT ID, temporada FROM chm_temporades WHERE fecapa_ID = %d LIMIT 1',
        (int) $configuracio['temporada_id']
    ), ARRAY_A);
    if (!$temporada) {
        throw new RuntimeException('No hi ha cap temporada local mapejada amb aquest ID FECAPA.');
    }

    $competicions = $wpdb->get_results($wpdb->prepare(
        'SELECT c.ID, c.fecapa_ID FROM chm_competicions c '
            . 'INNER JOIN chm_lnk_temporades_categories tc ON tc.ID = c.temporada_categoria_ID '
            . 'WHERE tc.temporada_ID = %d AND c.fecapa_ID IS NOT NULL',
        (int) $temporada['ID']
    ), ARRAY_A);
    $competicioLocalPerFecapa = [];
    foreach ($competicions as $competicio) {
        $id = (int) $competicio['fecapa_ID'];
        if (isset($competicioLocalPerFecapa[$id])) {
            throw new RuntimeException('Hi ha més d’una competició local amb el mateix ID FECAPA: ' . $id);
        }
        $competicioLocalPerFecapa[$id] = (int) $competicio['ID'];
    }

    $equips = $wpdb->get_results(
        'SELECT ID, fecapa_ID, equip FROM chm_equips WHERE fecapa_ID IS NOT NULL',
        ARRAY_A
    );
    $equipLocalPerFecapa = [];
    $fecapaPerEquipLocal = [];
    foreach ($equips as $equip) {
        $id = (int) $equip['fecapa_ID'];
        if (isset($equipLocalPerFecapa[$id])) {
            throw new RuntimeException('Hi ha més d’un equip local amb el mateix ID FECAPA: ' . $id);
        }
        $equipLocalPerFecapa[$id] = ['id' => (int) $equip['ID'], 'nom' => (string) $equip['equip']];
        $fecapaPerEquipLocal[(int) $equip['ID']] = $id;
    }

    $partitsLocals = $wpdb->get_results($wpdb->prepare(
        'SELECT p.ID, p.competicio_ID, c.fecapa_ID AS competicio_fecapa_ID, '
            . 'p.equip_local_ID, p.equip_local_categoria, p.equip_visitant_ID, p.equip_visitant_categoria, '
            . 'p.data, p.data_ajornament, p.equip_local_gols, p.equip_visitant_gols, '
            . 'p.fecapa_pista_ID, p.pista, el.equip AS equip_local, ev.equip AS equip_visitant '
            . 'FROM chm_partits p '
            . 'INNER JOIN chm_competicions c ON c.ID = p.competicio_ID '
            . 'INNER JOIN chm_lnk_temporades_categories tc ON tc.ID = c.temporada_categoria_ID '
            . 'INNER JOIN chm_equips el ON el.ID = p.equip_local_ID '
            . 'INNER JOIN chm_equips ev ON ev.ID = p.equip_visitant_ID '
            . 'WHERE tc.temporada_ID = %d AND c.fecapa_ID IS NOT NULL',
        (int) $temporada['ID']
    ), ARRAY_A);
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('No s’han pogut llegir els partits locals: ' . $wpdb->last_error);
    }

    $index = [];
    foreach ($partitsLocals as $local) {
        $clau = clubmanager_actualitzador_clau(
            (int) $local['competicio_fecapa_ID'],
            (int) ($fecapaPerEquipLocal[(int) $local['equip_local_ID']] ?? 0),
            $local['equip_local_categoria'],
            (int) ($fecapaPerEquipLocal[(int) $local['equip_visitant_ID']] ?? 0),
            $local['equip_visitant_categoria']
        );
        $index[$clau][] = $local;
    }

    $canvis = [];
    $senseMapatge = [];
    $ambiguus = [];
    foreach ($agenda as $partit) {
        if ($partit['id_club_local'] !== $idClub && $partit['id_club_visitant'] !== $idClub) {
            continue;
        }
        $idCompeticioFecapa = (int) ($partit['id_competicio'] ?? 0);
        $idLocalFecapa = (int) $partit['id_club_local'];
        $idVisitantFecapa = (int) $partit['id_club_visitant'];
        if (!isset($competicioLocalPerFecapa[$idCompeticioFecapa], $equipLocalPerFecapa[$idLocalFecapa], $equipLocalPerFecapa[$idVisitantFecapa])) {
            $senseMapatge[] = $partit;
            continue;
        }
        $clau = clubmanager_actualitzador_clau(
            $idCompeticioFecapa,
            $idLocalFecapa,
            ClientAgenda::lletraEquip((string) $partit['equip_local']),
            $idVisitantFecapa,
            ClientAgenda::lletraEquip((string) $partit['equip_visitant'])
        );
        $coincidencies = $index[$clau] ?? [];
        if (count($coincidencies) !== 1) {
            $ambiguus[] = ['partit' => $partit, 'coincidencies' => count($coincidencies)];
            continue;
        }

        $local = $coincidencies[0];
        $dataOficial = null;
        if (!empty($partit['data']) && !empty($partit['hora'])) {
            $dataOficial = $partit['data'] . ' ' . $partit['hora'] . ':00';
        }
        $dataBase = (string) $local['data'];
        $dataAjornament = $dataOficial !== null && $dataOficial !== $dataBase ? $dataOficial : null;
        $pistaId = (int) ($partit['id_pista'] ?? 0);
        $pistaId = $pistaId > 0 ? $pistaId : null;
        $pista = trim((string) ($partit['pista'] ?? '')) ?: null;
        $nous = [
            'data_ajornament' => $dataAjornament,
            'equip_local_gols' => $partit['gols_local'],
            'equip_visitant_gols' => $partit['gols_visitant'],
            'fecapa_pista_ID' => $pistaId,
            'pista' => $pista,
        ];
        $actuals = [
            'data_ajornament' => $local['data_ajornament'],
            'equip_local_gols' => $local['equip_local_gols'] === null ? null : (int) $local['equip_local_gols'],
            'equip_visitant_gols' => $local['equip_visitant_gols'] === null ? null : (int) $local['equip_visitant_gols'],
            'fecapa_pista_ID' => $local['fecapa_pista_ID'] === null ? null : (int) $local['fecapa_pista_ID'],
            'pista' => $local['pista'],
        ];
        $diferencies = [];
        foreach ($nous as $camp => $valor) {
            if ($valor !== $actuals[$camp]) {
                $diferencies[$camp] = ['actual' => $actuals[$camp], 'nou' => $valor];
            }
        }
        if ($diferencies !== []) {
            $canvis[] = ['local' => $local, 'partit' => $partit, 'diferencies' => $diferencies, 'valors' => $nous];
        }
    }
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('No s’han pogut completar les consultes de comparació.');
    }

    return ['temporada' => $temporada, 'canvis' => $canvis, 'sense_mapatge' => $senseMapatge, 'ambiguus' => $ambiguus];
}

function clubmanager_actualitzador_clau(int $competicio, int $clubLocal, mixed $lletraLocal, int $clubVisitant, mixed $lletraVisitant): string
{
    return implode('|', [$competicio, $clubLocal, strtoupper(trim((string) $lletraLocal)), $clubVisitant, strtoupper(trim((string) $lletraVisitant))]);
}

/** Aplica els canvis comparats dins d'una transacció. */
function clubmanager_actualitzador_aplicar(array $comparacio): int
{
    global $wpdb;
    $wpdb->query('START TRANSACTION');
    try {
        $actualitzats = 0;
        foreach ($comparacio['canvis'] as $canvi) {
            $valors = $canvi['valors'];
            $resultat = $wpdb->update('chm_partits', [
                'data_ajornament' => $valors['data_ajornament'],
                'equip_local_gols' => $valors['equip_local_gols'],
                'equip_visitant_gols' => $valors['equip_visitant_gols'],
                'fecapa_pista_ID' => $valors['fecapa_pista_ID'],
                'pista' => $valors['pista'],
            ], ['ID' => (int) $canvi['local']['ID']]);
            if ($resultat === false) {
                throw new RuntimeException('No s’ha pogut actualitzar el partit local #' . $canvi['local']['ID'] . '.');
            }
            $actualitzats += $resultat > 0 ? 1 : 0;
        }
        $wpdb->query('COMMIT');
        return $actualitzats;
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        throw $error;
    }
}

function clubmanager_actualitzador_pagina_admin(): void
{
    if (!current_user_can('gestio_agenda_club')) {
        wp_die('No tens permisos per accedir a aquesta pàgina.');
    }
    $comparacio = null;
    $missatge = '';
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_admin_referer('clubmanager_actualitzador_partits');
            $comparacio = clubmanager_actualitzador_comparar();
            if (isset($_POST['clubmanager_aplicar']) && $comparacio['canvis'] !== []) {
                $quantitat = clubmanager_actualitzador_aplicar($comparacio);
                $missatge = 'S’han aplicat els canvis a ' . $quantitat . ' partits.';
                $comparacio = null;
            }
        }
    } catch (Throwable $error) {
        error_log('[ClubManager actualitzador] ' . $error->getMessage());
        $missatge = 'No s’ha pogut completar l’operació. Revisa el registre PHP per veure’n el detall.';
    }

    echo '<div class="wrap"><h1>Actualització de partits FECAPA</h1>';
    if ($missatge !== '') {
        echo '<div class="notice notice-info"><p>' . esc_html($missatge) . '</p></div>';
    }
    echo '<p>Compara dates, resultats i pistes de la temporada mapejada. Les dades només es desen quan confirmes l’aplicació.</p>';
    echo '<form method="post">';
    wp_nonce_field('clubmanager_actualitzador_partits');
    submit_button($comparacio === null ? 'Comparar amb FECAPA' : 'Torna a comparar', 'secondary', 'clubmanager_comparar');
    if ($comparacio !== null) {
        echo '<h2>Canvis proposats: ' . count($comparacio['canvis']) . '</h2>';
        if ($comparacio['canvis'] === []) {
            echo '<p>No hi ha diferències als partits aparellats.</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr><th>Partit local</th><th>Partit FECAPA</th><th>Canvis</th></tr></thead><tbody>';
            foreach ($comparacio['canvis'] as $canvi) {
                $local = $canvi['local'];
                $fecapa = $canvi['partit'];
                $equipsLocal = $local['equip_local'] . ($local['equip_local_categoria'] ? ' ' . $local['equip_local_categoria'] : '')
                    . ' – ' . $local['equip_visitant'] . ($local['equip_visitant_categoria'] ? ' ' . $local['equip_visitant_categoria'] : '');
                $equipsFecapa = $fecapa['equip_local'] . ' – ' . $fecapa['equip_visitant'];
                $canvisText = [];
                foreach ($canvi['diferencies'] as $camp => $diferencia) {
                    $etiqueta = ['data_ajornament' => 'Data', 'equip_local_gols' => 'Gols local', 'equip_visitant_gols' => 'Gols visitant', 'fecapa_pista_ID' => 'ID pista FECAPA', 'pista' => 'Pista'][$camp];
                    $canvisText[] = esc_html($etiqueta . ': ' . ($diferencia['actual'] ?? '—') . ' → ' . ($diferencia['nou'] ?? '—'));
                }
                echo '<tr><td>#' . (int) $local['ID'] . ' · ' . esc_html($equipsLocal) . '</td><td>' . esc_html($equipsFecapa) . '</td><td>' . implode('<br>', $canvisText) . '</td></tr>';
            }
            echo '</tbody></table>';
            echo '<p class="description">La data base original es conserva; quan canvia respecte de FECAPA, s’actualitza <code>data_ajornament</code>. Si torna a coincidir, s’esborra l’ajornament.</p>';
            submit_button('Aplica els canvis mostrats', 'primary', 'clubmanager_aplicar');
        }
        if ($comparacio['sense_mapatge'] !== []) {
            echo '<h2>Partits FECAPA pendents de mapatge (' . count($comparacio['sense_mapatge']) . ')</h2><ul>';
            foreach ($comparacio['sense_mapatge'] as $partit) {
                echo '<li>' . esc_html($partit['competicio'] . ': ' . $partit['equip_local'] . ' – ' . $partit['equip_visitant']) . '</li>';
            }
            echo '</ul><p>No s’han modificat.</p>';
        }
        if ($comparacio['ambiguus'] !== []) {
            echo '<h2>Partits sense coincidència única (' . count($comparacio['ambiguus']) . ')</h2><ul>';
            foreach ($comparacio['ambiguus'] as $element) {
                $partit = $element['partit'];
                echo '<li>' . esc_html($partit['competicio'] . ': ' . $partit['equip_local'] . ' – ' . $partit['equip_visitant'] . ' (coincidències: ' . $element['coincidencies'] . ')') . '</li>';
            }
            echo '</ul><p>No s’han modificat per evitar actualitzacions incorrectes.</p>';
        }
    }
    echo '</form></div>';
}

function clubmanager_actualitzador_registrar_pagina(): void
{
    if (function_exists('add_management_page')) {
        add_management_page('Actualització de partits', 'Actualització de partits', 'gestio_agenda_club', 'clubmanager-actualitzador-partits', 'clubmanager_actualitzador_pagina_admin');
    }
}

if (function_exists('add_action')) {
    add_action('admin_menu', 'clubmanager_actualitzador_registrar_pagina');
}
