<?php

declare(strict_types=1);

/**
 * Prototipus d'administració per relacionar els registres locals amb els IDs
 * de FECAPA. Només desa els mapatges que un administrador hagi seleccionat.
 */
function clubmanager_mapeig_carregar_dades(): array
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
        throw new RuntimeException('Aquesta pàgina s’ha d’executar dins de WordPress.');
    }

    $agenda = new ClientAgenda((int) $configuracio['temporada_id']);
    $partits = $agenda->obtenirPartits();
    $idClub = $agenda->identificarIdClub($partits, (string) $configuracio['club']);
    $partitsClub = $agenda->filtrarPerClub($partits, $idClub);

    $competicionsFecapa = [];
    $equipsFecapa = [];
    $anysPartits = [];
    foreach ($partitsClub as $partit) {
        if (isset($partit['id_competicio']) && $partit['id_competicio'] !== null) {
            $idCompeticio = (int) $partit['id_competicio'];
            $competicionsFecapa[$idCompeticio][(string) $partit['competicio']] = true;
        }
        foreach ([['id_club_local', 'equip_local'], ['id_club_visitant', 'equip_visitant']] as [$campId, $campNom]) {
            $idEquip = (int) $partit[$campId];
            $nomEquip = (string) $partit[$campNom];
            $equipsFecapa[$idEquip][$nomEquip] = true;
        }
        if (!empty($partit['data'])) {
            $anysPartits[] = (int) substr((string) $partit['data'], 0, 4);
        }
    }

    ksort($competicionsFecapa);
    $competicionsFecapa = array_map(static fn (array $noms): string => implode(' / ', array_keys($noms)), $competicionsFecapa);
    ksort($equipsFecapa);
    $equipsFecapa = array_map(static function (array $noms): string {
        $noms = array_keys($noms);
        sort($noms, SORT_NATURAL | SORT_FLAG_CASE);
        return implode(' / ', $noms);
    }, $equipsFecapa);

    $temporades = $wpdb->get_results(
        'SELECT ID, `fecapa ID` AS fecapa_id, temporada FROM chm_temporades ORDER BY data_inicial DESC',
        ARRAY_A
    );
    $competicions = $wpdb->get_results(
        'SELECT c.ID, c.`fecapa ID` AS fecapa_id, c.competicio, c.grup, '
            . 'tc.temporada_ID AS temporada_id, t.temporada '
            . 'FROM chm_competicions c '
            . 'LEFT JOIN chm_lnk_temporades_categories tc ON tc.ID = c.temporada_categoria_ID '
            . 'LEFT JOIN chm_temporades t ON t.ID = tc.temporada_ID '
            . 'ORDER BY t.data_inicial DESC, c.competicio, c.grup',
        ARRAY_A
    );
    $equips = $wpdb->get_results(
        'SELECT ID, `fecapa ID` AS fecapa_id, equip, localitat FROM chm_equips ORDER BY equip',
        ARRAY_A
    );
    if ($wpdb->last_error !== '') {
        throw new RuntimeException('No s’han pogut llegir les taules locals de temporada, competició i equips.');
    }

    $temporadaProposada = null;
    if ($anysPartits !== []) {
        $anysPartits = array_values(array_unique($anysPartits));
        sort($anysPartits);
        $anyPrimerPartit = min($anysPartits);
        $anyInici = $anyPrimerPartit;
        $anyFinal = $anyPrimerPartit + 1;
        // Les temporades d'hoquei que travessen dos anys es representen com YYYY-YYYY.
        // Si el primer partit cau abans de juliol, pertany a la temporada iniciada l'any anterior.
        foreach ($partitsClub as $partit) {
            if (!empty($partit['data']) && (int) substr((string) $partit['data'], 0, 4) === $anyPrimerPartit) {
                $mesPrimerPartit = (int) substr((string) $partit['data'], 5, 2);
                if ($mesPrimerPartit < 7) {
                    $anyInici--;
                    $anyFinal--;
                }
                break;
            }
        }
        $nomTemporada = $anyInici . '-' . $anyFinal;
        foreach ($temporades as $temporada) {
            if ((string) $temporada['temporada'] === $nomTemporada) {
                $temporadaProposada = (int) $temporada['ID'];
                break;
            }
        }
    }

    return [
        'fecapa_temporada_id' => (int) $configuracio['temporada_id'],
        'fecapa_club_id' => $idClub,
        'partits_compte' => count($partitsClub),
        'temporada_proposada_id' => $temporadaProposada,
        'temporades' => $temporades,
        'competicions_fecapa' => $competicionsFecapa,
        'competicions' => $competicions,
        'equips_fecapa' => $equipsFecapa,
        'equips' => $equips,
    ];
}

/** Desa les seleccions de mapatge en una transacció, sense sobreescriure valors diferents. */
function clubmanager_mapeig_desar(array $dades, array $entrada): int
{
    global $wpdb;

    $seleccions = $entrada['mapeigs'] ?? [];
    if (!is_array($seleccions)) {
        throw new InvalidArgumentException('Les seleccions de mapatge no són vàlides.');
    }
    foreach (['temporades', 'competicions', 'equips'] as $tipus) {
        if (isset($seleccions[$tipus]) && !is_array($seleccions[$tipus])) {
            throw new InvalidArgumentException('Les seleccions de mapatge no són vàlides.');
        }
    }

    $idsTemporadaFecapa = [(string) $dades['fecapa_temporada_id']];
    $ops = [];
    $localsTemporada = [];
    foreach ($dades['temporades'] as $temporada) {
        $localsTemporada[(int) $temporada['ID']] = true;
    }
    foreach ($idsTemporadaFecapa as $idFecapa) {
        $idLocal = absint($seleccions['temporades'][$idFecapa] ?? 0);
        if ($idLocal > 0) {
            if (!isset($localsTemporada[$idLocal])) {
                throw new InvalidArgumentException('S’ha seleccionat una temporada local desconeguda.');
            }
            $ops[] = ['chm_temporades', $idLocal, (int) $idFecapa, 'temporada'];
        }
    }

    $temporadaLocalId = absint($seleccions['temporades'][(string) $dades['fecapa_temporada_id']] ?? 0);
    if ($temporadaLocalId === 0) {
        foreach ($dades['temporades'] as $temporada) {
            if ((string) ($temporada['fecapa_id'] ?? '') === (string) $dades['fecapa_temporada_id']) {
                $temporadaLocalId = (int) $temporada['ID'];
                break;
            }
        }
    }

    $seleccioCompeticions = $seleccions['competicions'] ?? [];
    if (is_array($seleccioCompeticions)) {
        $localsCompeticio = [];
        foreach ($dades['competicions'] as $competicio) {
            $localsCompeticio[(int) $competicio['ID']] = $competicio;
        }
        foreach ($dades['competicions_fecapa'] as $idFecapa => $_nom) {
            $idLocal = absint($seleccioCompeticions[(string) $idFecapa] ?? 0);
            if ($idLocal === 0) {
                continue;
            }
            if (!isset($localsCompeticio[$idLocal])) {
                throw new InvalidArgumentException('S’ha seleccionat una competició local desconeguda.');
            }
            if ($temporadaLocalId === 0 || (int) $localsCompeticio[$idLocal]['temporada_id'] !== $temporadaLocalId) {
                throw new InvalidArgumentException('Les competicions seleccionades han de pertànyer a la temporada local triada.');
            }
            $ops[] = ['chm_competicions', $idLocal, (int) $idFecapa, 'competició', $temporadaLocalId];
        }
    }

    $seleccioEquips = $seleccions['equips'] ?? [];
    if (is_array($seleccioEquips)) {
        $localsEquip = [];
        foreach ($dades['equips'] as $equip) {
            $localsEquip[(int) $equip['ID']] = $equip;
        }
        foreach ($dades['equips_fecapa'] as $idFecapa => $_nom) {
            $idLocal = absint($seleccioEquips[(string) $idFecapa] ?? 0);
            if ($idLocal === 0) {
                continue;
            }
            if (!isset($localsEquip[$idLocal])) {
                throw new InvalidArgumentException('S’ha seleccionat un equip local desconegut.');
            }
            $ops[] = ['chm_equips', $idLocal, (int) $idFecapa, 'equip'];
        }
    }

    foreach (['temporades' => 'temporada', 'competicions' => 'competició', 'equips' => 'equip'] as $tipus => $etiqueta) {
        $localsUsats = [];
        foreach ($ops as $operacio) {
            [$taula, $idLocal, $_idFecapa, $tipusOperacio] = $operacio;
            if ($tipusOperacio !== $etiqueta) {
                continue;
            }
            if (isset($localsUsats[$idLocal])) {
                throw new InvalidArgumentException('Un registre local no es pot assignar a més d’un ID FECAPA del mateix tipus.');
            }
            $localsUsats[$idLocal] = true;
        }
    }

    if ($wpdb->query('START TRANSACTION') === false) {
        throw new RuntimeException('No s’ha pogut iniciar la transacció de mapatge.');
    }
    $actualitzats = 0;
    try {
        foreach ($ops as $operacio) {
            [$taula, $idLocal, $idFecapa, $tipus] = $operacio;
            $temporadaAbast = $operacio[4] ?? null;
            $actual = $wpdb->get_var($wpdb->prepare(
                "SELECT `fecapa ID` FROM {$taula} WHERE ID = %d",
                $idLocal
            ));
            if ($actual !== null && (string) $actual !== (string) $idFecapa && (int) $actual !== 0) {
                throw new RuntimeException("El mapatge existent de {$tipus} ID {$idLocal} és diferent; no s’ha sobreescrit.");
            }

            if ($taula === 'chm_competicions') {
                $duplicat = $wpdb->get_var($wpdb->prepare(
                    'SELECT c.ID FROM chm_competicions c '
                        . 'INNER JOIN chm_lnk_temporades_categories tc ON tc.ID = c.temporada_categoria_ID '
                        . 'WHERE c.`fecapa ID` = %d AND tc.temporada_ID = %d AND c.ID <> %d LIMIT 1',
                    $idFecapa,
                    (int) $temporadaAbast,
                    $idLocal
                ));
            } else {
                $duplicat = $wpdb->get_var($wpdb->prepare(
                    "SELECT ID FROM {$taula} WHERE `fecapa ID` = %d AND ID <> %d LIMIT 1",
                    $idFecapa,
                    $idLocal
                ));
            }
            if ($duplicat !== null) {
                throw new RuntimeException("L’ID FECAPA {$idFecapa} ja està assignat a un altre registre de {$tipus}.");
            }

            if ($actual !== null && (int) $actual === $idFecapa) {
                continue;
            }
            $resultat = $wpdb->query($wpdb->prepare(
                "UPDATE {$taula} SET `fecapa ID` = %d WHERE ID = %d AND (`fecapa ID` IS NULL OR `fecapa ID` = 0)",
                $idFecapa,
                $idLocal
            ));
            if ($resultat === false) {
                throw new RuntimeException("No s’ha pogut desar el mapatge de {$tipus} ID {$idLocal}.");
            }
            if ($resultat > 0) {
                $actualitzats++;
            }
        }
        if ($wpdb->query('COMMIT') === false) {
            throw new RuntimeException('No s’ha pogut confirmar la transacció de mapatge.');
        }
    } catch (Throwable $error) {
        $wpdb->query('ROLLBACK');
        throw $error;
    }

    return $actualitzats;
}

function clubmanager_mapeig_refrescar_cache(array $dades, array $entrada): array
{
    $seleccions = $entrada['mapeigs'] ?? [];
    foreach ([
        'temporades' => 'temporades',
        'competicions' => 'competicions',
        'equips' => 'equips',
    ] as $tipus => $clauDades) {
        foreach (($seleccions[$tipus] ?? []) as $idFecapa => $idLocal) {
            $idLocal = absint($idLocal);
            if ($idLocal === 0) {
                continue;
            }
            foreach ($dades[$clauDades] as &$local) {
                if ((int) $local['ID'] === $idLocal) {
                    $local['fecapa_id'] = (int) $idFecapa;
                    break;
                }
            }
            unset($local);
        }
    }

    return $dades;
}

function clubmanager_mapeig_render_select(string $tipus, int $idFecapa, string $nomFecapa, array $locals, ?int $proposat = null, ?int $temporadaId = null): void
{
    $seleccionat = $proposat ?? 0;
    $localsDisponibles = $locals;
    if ($temporadaId !== null) {
        $localsDisponibles = array_values(array_filter($locals, static fn (array $local): bool =>
            (int) ($local['temporada_id'] ?? 0) === $temporadaId
        ));
    }
    foreach ($localsDisponibles as $local) {
        if ((string) ($local['fecapa_id'] ?? '') === (string) $idFecapa) {
            $seleccionat = (int) $local['ID'];
            break;
        }
    }

    echo '<tr><td>' . esc_html((string) $idFecapa) . '</td><td>' . esc_html($nomFecapa) . '</td><td>';
    echo '<select name="mapeigs[' . esc_attr($tipus) . '][' . esc_attr((string) $idFecapa) . ']">';
    echo '<option value="0">— Sense mapar —</option>';
    foreach ($localsDisponibles as $local) {
        if (isset($local['equip'])) {
            $nomLocal = $local['equip'];
        } elseif (isset($local['competicio'])) {
            $nomLocal = trim($local['competicio'] . ' ' . ($local['grup'] ?? ''));
        } else {
            $nomLocal = $local['temporada'];
        }
        $etiqueta = '#' . $local['ID'] . ' — ' . $nomLocal;
        if (!empty($local['temporada']) && isset($local['competicio'])) {
            $etiqueta .= ' (' . $local['temporada'] . ')';
        } elseif (!empty($local['localitat'])) {
            $etiqueta .= ' (' . $local['localitat'] . ')';
        }
        printf(
            '<option value="%s" %s>%s</option>',
            esc_attr((string) $local['ID']),
            selected($seleccionat, (int) $local['ID'], false),
            esc_html($etiqueta)
        );
    }
    echo '</select></td></tr>';
}

function clubmanager_mapeig_pagina_admin(): void
{
    if (!current_user_can('gestio_agenda_club')) {
        wp_die('No tens permisos per gestionar els mapatges FECAPA.');
    }

    $missatge = '';
    $error = '';
    $clauCache = 'clubmanager_mapeig_' . get_current_user_id();
    $dades = get_transient($clauCache);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $accio = isset($_POST['clubmanager_mapeig_accio'])
            ? sanitize_key(wp_unslash($_POST['clubmanager_mapeig_accio']))
            : '';
        check_admin_referer($accio === 'desar' ? 'clubmanager_mapeig_desar' : 'clubmanager_mapeig_carregar');
        try {
            if ($accio === 'carregar') {
                $dades = clubmanager_mapeig_carregar_dades();
                set_transient($clauCache, $dades, 15 * MINUTE_IN_SECONDS);
                $missatge = 'Agenda FECAPA i registres locals carregats en mode de lectura.';
            } elseif ($accio === 'desar') {
                // Torna a consultar l’origen per validar que els IDs enviats encara hi són.
                $dades = clubmanager_mapeig_carregar_dades();
                $entrada = wp_unslash($_POST);
                $actualitzats = clubmanager_mapeig_desar($dades, $entrada);
                $dades = clubmanager_mapeig_refrescar_cache($dades, $entrada);
                set_transient($clauCache, $dades, 15 * MINUTE_IN_SECONDS);
                $missatge = $actualitzats === 0
                    ? 'No hi havia mapatges nous per desar.'
                    : "S’han desat {$actualitzats} mapatges.";
            } else {
                throw new InvalidArgumentException('Acció no reconeguda.');
            }
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }
    }

    echo '<div class="wrap"><h1>Mapatges de l’agenda FECAPA</h1>';
    echo '<p>Aquesta eina desa només els camps <code>fecapa ID</code> seleccionats. No crea partits ni modifica publicacions de WordPress.</p>';
    $extensions = [
        'cURL' => extension_loaded('curl'),
        'DOM' => class_exists('DOMDocument'),
        'mbstring' => extension_loaded('mbstring'),
    ];
    echo '<h2>Diagnòstic del servidor</h2><ul>';
    echo '<li>PHP ' . esc_html(PHP_VERSION) . '</li>';
    foreach ($extensions as $nom => $disponible) {
        echo '<li>' . esc_html($nom) . ': ' . ($disponible ? 'disponible' : '<strong>falta</strong>') . '</li>';
    }
    echo '<li>Configuració local: ' . (is_file(dirname(__DIR__) . '/config.php') ? 'trobada' : '<strong>no trobada</strong>') . '</li>';
    echo '</ul><p>El botó de càrrega comprova també l’accés HTTPS a FECAPA. Si falla, el detall queda al log d’errors PHP del servidor.</p>';
    if ($missatge !== '') {
        echo '<div class="notice notice-success"><p>' . esc_html($missatge) . '</p></div>';
    }
    if ($error !== '') {
        echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
    }

    echo '<form method="post">';
    wp_nonce_field('clubmanager_mapeig_carregar');
    echo '<input type="hidden" name="clubmanager_mapeig_accio" value="carregar">';
    submit_button('Carrega agenda i mapatges', 'secondary');
    echo '</form>';

    if (!is_array($dades)) {
        echo '</div>';
        return;
    }

    echo '<p>Temporada FECAPA <strong>' . esc_html((string) $dades['fecapa_temporada_id']) . '</strong>; club configurat amb ID FECAPA <strong>' . esc_html((string) $dades['fecapa_club_id']) . '</strong>; partits llegits: <strong>' . esc_html((string) $dades['partits_compte']) . '</strong>.</p>';
    echo '<form method="post">';
    wp_nonce_field('clubmanager_mapeig_desar');
    echo '<input type="hidden" name="clubmanager_mapeig_accio" value="desar">';

    echo '<h2>Temporada</h2><table class="widefat striped"><thead><tr><th>ID FECAPA</th><th>ID local</th><th>Temporada</th></tr></thead><tbody>';
    clubmanager_mapeig_render_select(
        'temporades',
        (int) $dades['fecapa_temporada_id'],
        'ID de temporada de FECAPA',
        $dades['temporades'],
        $dades['temporada_proposada_id']
    );
    echo '</tbody></table>';

    echo '<h2>Competicions de l’agenda</h2><table class="widefat striped"><thead><tr><th>ID FECAPA</th><th>Competició FECAPA</th><th>Competició local</th></tr></thead><tbody>';
    foreach ($dades['competicions_fecapa'] as $id => $nom) {
        $temporadaLocal = $dades['temporada_proposada_id'];
        foreach ($dades['temporades'] as $temporada) {
            if ((string) ($temporada['fecapa_id'] ?? '') === (string) $dades['fecapa_temporada_id']) {
                $temporadaLocal = (int) $temporada['ID'];
                break;
            }
        }
        clubmanager_mapeig_render_select('competicions', (int) $id, (string) $nom, $dades['competicions'], null, $temporadaLocal);
    }
    echo '</tbody></table>';

    echo '<h2>Clubs dels partits</h2><table class="widefat striped"><thead><tr><th>ID FECAPA</th><th>Noms observats a l’agenda</th><th>Club local</th></tr></thead><tbody>';
    foreach ($dades['equips_fecapa'] as $id => $nom) {
        clubmanager_mapeig_render_select('equips', (int) $id, (string) $nom, $dades['equips']);
    }
    echo '</tbody></table>';

    echo '<p>Revisa cada selecció. Els mapatges existents diferents no se sobreescriuen; una col·lisió atura tota la transacció.</p>';
    submit_button('Desa els mapatges seleccionats');
    echo '</form></div>';
}

function clubmanager_mapeig_registrar_pagina(): void
{
    if (function_exists('add_management_page')) {
        add_management_page(
            'Mapatges FECAPA',
            'Mapatges FECAPA',
            'gestio_agenda_club',
            'clubmanager-mapeigs',
            'clubmanager_mapeig_pagina_admin'
        );
    }
}

if (function_exists('add_action')) {
    add_action('admin_menu', 'clubmanager_mapeig_registrar_pagina');
}
