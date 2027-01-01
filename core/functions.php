<?php
/**
 * SHA 2026 - Fonctions Core (RAM Powered)
 */

/** Vrai si cette IP est déclarée comme PC dans home_structure.conf */
function is_configured_pc($ip, $conf_path = null) {
    $conf_path = $conf_path ?? dirname(__DIR__) . '/config/home_structure.conf';
    $rooms = file_exists($conf_path) ? parse_ini_file($conf_path, true) : false;
    if (!$ip || !is_array($rooms)) return false;

    foreach ($rooms as $room) {
        if (!is_array($room)) continue;
        foreach (array_merge((array)($room['devices'] ?? []), (array)($room['pcs'] ?? [])) as $dev) {
            $parts = array_map('trim', explode('|', (string)$dev));
            if ($parts[0] === 'pc' && ($parts[1] ?? '') === $ip) return true;
        }
    }
    return false;
}

/**
 * Exécute toutes les commandes et renvoie true seulement si aucune n'a échoué
 */
function run_cmds(array $cmds) {
    $ok = true;
    foreach ($cmds as $cmd) {
        $output = [];
        $code = 1;
        @exec($cmd, $output, $code);
        if ($code !== 0) $ok = false;
    }
    return $ok;
}

if (!function_exists('handle_device_action')) {
    /**
     * Traite les actions interactives (Tasmota, ADB Android, Gradation OpenBeken, etc.)
     */
    function handle_device_action() {
        // --- 1. LECTURE PRÉALABLE DE LA CONFIGURATION MQTT DEPUIS APP.CONF ---
        $mqtt_user = "";
        $mqtt_pass = "";
        $app_conf_path = dirname(__DIR__) . '/config/app.conf';
        if (file_exists($app_conf_path)) {
            $app_config = parse_ini_file($app_conf_path, true);
            if (isset($app_config['MQTT'])) {
                $mqtt_user = $app_config['MQTT']['user'] ?? $mqtt_user;
                $mqtt_pass = $app_config['MQTT']['password'] ?? $mqtt_pass;
                $mqtt_host = $app_config['MQTT']['host'] ?? $mqtt_host;
            }
        }
        $auth_part = "-h " . escapeshellarg($mqtt_host) . " -u " . escapeshellarg($mqtt_user) . " -P " . escapeshellarg($mqtt_pass);

        

// --- NOUVEAU CAS : REQUÊTE DE GRADATION VIA LE CURSEUR ---
        if (isset($_POST['ip']) && isset($_POST['action']) && isset($_POST['value'])) {
            header('Content-Type: application/json');
            $ip = filter_var($_POST['ip'], FILTER_VALIDATE_IP);
            $action = $_POST['action']; // 'dimmer'
            $value = intval($_POST['value']);

            if (!$ip) {
                echo json_encode(['success' => false, 'message' => 'IP invalide']);
                exit;
            }

            if ($action === 'dimmer') {
            // 💡 EXTRACTION DYNAMIQUE DU NOM MQTT DEPUIS LE CACHE RAM
            $mqtt_name = "";
            $cache_file = '/var/www/html/sha/data/sha_live.json';
            
            if (file_exists($cache_file)) {
                $live_data = json_decode(@file_get_contents($cache_file), true);
                // 🛡️ On ajoute trim() pour éliminer d'éventuels espaces ou retours à la ligne du script Python
                $mqtt_name = trim($live_data['devices'][$ip]['mqtt_name'] ?? "");
            }

            // Sécurité si le module n'a pas encore envoyé de trame au cache builder
            if (empty($mqtt_name)) {
                echo json_encode(['success' => false, 'message' => 'Nom MQTT introuvable dans le cache']);
                exit;
            }

            // 🔍 Détection spécifique du Shelly Dimmer 2
            $is_dimmer2 = (strpos(strtolower($mqtt_name), 'dimmer2') !== false);

            if ($is_dimmer2) {
                // ==========================================
                // CAS 1 : Shelly Dimmer 2 (Génération 1)
                // ==========================================
                $topic = "shellies/" . $mqtt_name . "/light/0/set";
                
                // On construit le JSON attendu par Shelly en sécurisant la valeur reçue (0-100)
                $payload = '{"turn":"on","brightness":' . intval($value) . '}';
                
                // Utilisation de escapeshellarg() pour éviter tout problème de guillemets dans le exec
                $cmd = "mosquitto_pub " . $auth_part . " -t " . escapeshellarg($topic) . " -m " . escapeshellarg($payload) . " > /dev/null 2>&1";
                $ok = run_cmds([$cmd]);

            } else {
                // ==========================================
                // CAS 2 : ALIGNEMENT DE SYNTAXE SUR LE BLOC OBK (OpenBeken)
                // ==========================================
                
                // Étape A : On applique l'intensité sur le canal 1
                $cmds = [];
                $cmds[] = "mosquitto_pub $auth_part -t " . escapeshellarg($mqtt_name . '/1/set') . " -m '{$value}' > /dev/null 2>&1";

                // Étape B : Sécurité - On s'assure que la lampe est déverrouillée (1)
                $cmds[] = "mosquitto_pub $auth_part -t " . escapeshellarg($mqtt_name . '/led_enableAll') . " -m '1' > /dev/null 2>&1";

                // Étape C : On force le canal 0 (couleur) à 0 à chaque changement
                $cmds[] = "mosquitto_pub $auth_part -t " . escapeshellarg($mqtt_name . '/0/set') . " -m '0' > /dev/null 2>&1";
                $ok = run_cmds($cmds);
            }

            if (!$ok) {
                echo json_encode(['success' => false, 'message' => 'Échec de la commande MQTT']);
                exit;
            }
                // 💾 [A.S.H.E.S. FEATURE] SAUVEGARDE PERSISTANTE LOCALE DU DIMMER
                            $local_states_file = dirname($cache_file) . '/dimmer_states.json';
                            $local_states = [];
                            if (file_exists($local_states_file)) {
                                $local_states = json_decode(@file_get_contents($local_states_file), true) ?? [];
                            }
                            // On associe l'intensité à l'IP de l'appareil
                            $local_states[$ip] = intval($value);
                            @file_put_contents($local_states_file, json_encode($local_states));

    echo json_encode(['success' => true, 'message' => 'Intensité et état appliqués']);
    exit;
}
            
            echo json_encode(['success' => false, 'message' => 'Action inconnue']);
            exit;
        }

        // --- TRAITEMENT TRADITIONNEL DES ETATS (ON / OFF) ---
        if (isset($_POST['action']) && isset($_POST['ip'])) {
            header('Content-Type: application/json');

            $ip = filter_var($_POST['ip'], FILTER_VALIDATE_IP);
            $target_state = ($_POST['action'] === 'ON') ? 'ON' : 'OFF';
            $type = $_POST['type'] ?? 'socket';
            $relay_or_mac = $_POST['relay'] ?? '';
            
            // --- 💡 EXTRACTION DU NOM MQTT DEPUIS LE NOUVEAU CACHE PYTHON ---
            $mqtt_name = "";
            $cache_file = '/var/www/html/sha/data/sha_live.json';
            if (file_exists($cache_file)) {
                $live_data = json_decode(@file_get_contents($cache_file), true);
                // On récupère la clé 'mqtt_name' magiquement créée par le script Python
                $mqtt_name = $live_data['devices'][$ip]['mqtt_name'] ?? "";
            }

            if (!$ip) {
                echo json_encode(['success' => false, 'message' => 'Paramètres invalides']);
                exit;
            }

           


            // Le flag $is_shelly s'active car le nom contient "shelly"
            $is_shelly = (strpos($mqtt_name, 'helly') !== false);

            if ($is_shelly) {
                // 🔍 Détection spécifique du Shelly Dimmer 2
                $is_dimmer2 = (strpos(strtolower($mqtt_name), 'dimmer2') !== false);

                if ($is_dimmer2) {
                    // ==========================================
                    // CAS 1 : Shelly Dimmer 2 (Génération 1)
                    // ==========================================
                    
                    // 💡 Note : Si ton $mqtt_name en BDD contient DÉJÀ toute la chaîne "Shelly_Dimmer2_BZ_...", 
                    // retire le "shellies/" ci-dessous pour ne pas doubler le préfixe.
                    $topic = "shellies/" . $mqtt_name . "/light/0/command"; 
                    
                    // Le Dimmer 1ère gen attend "on" ou "off" en minuscules
                    $payload = strtolower($target_state); 

                } else {
                    // ==========================================
                    // CAS 2 : Shelly Classique (Génération 2/3 - RPC)
                    // ==========================================
                    $topic = $mqtt_name . "/rpc";
                    $rpc_bool = ($target_state === 'ON') ? 'true' : 'false';
                    
                    // 💡 Gestion des IDs de Triggers
                    $trigger_id = intval($relay_or_mac); // ID du trigger pour le suivi (ex: 1, 2, 3...)
                    $switch_id = $trigger_id;        // Index du switch interne Shelly (ex: 0, 1, 2...)
                    if ($switch_id < 0) $switch_id = 0;

                    $payload = '{"id":' . $trigger_id . ',"src":"sha_backend","method":"Switch.Set","params":{"id":' . $switch_id . ',"on":' . $rpc_bool . '}}';
                }

                // 🚀 Génération de la commande commune mosquitto_pub
                $cmd = trim("mosquitto_pub " . $auth_part) . " -t " . escapeshellarg($topic) . " -m " . escapeshellarg($payload);
                
                // --- EXÉCUTION DU SCRIPT MQTT ---
                // Le "2>&1" permet de capturer les messages d'erreur système (droits, binaire manquant, etc.)
                @exec($cmd . " 2>&1", $output, $return_var);

                if ($return_var === 0) {
                    // Succès : On confirme le nouvel état au JavaScript pour mettre l'UI à jour
                    echo json_encode([
                        'success' => true, 
                        'new_state' => $target_state
                    ]);
                } else {
                    // Échec de la commande mosquitto_pub
                    echo json_encode([
                        'success' => false, 
                        'message' => 'Échec de la commande MQTT (Code ' . $return_var . ')'
                    ]);
                }
                exit;
            }

            // --- CAS EXCLUSIF : MACHINE WINDOWS PC ---
            if ($type === 'pc') {
                if ($target_state === 'ON') {
                    $success = send_wake_on_lan($relay_or_mac);
                    if ($success) {
                        echo json_encode(['success' => true, 'new_state' => 'ON']);
                    } else {
                        echo json_encode(['success' => false, 'message' => "Échec de l'allumage à distance (WOL)"]);
                    }
                } else {
                    if (!is_configured_pc($ip)) {
                        echo json_encode(['success' => false, 'message' => 'PC non configuré']);
                    exit;
                        }
                    $win_user = "guest";
                    $win_pass = "";
                    $app_conf_path = dirname(__DIR__) . '/config/app.conf';

                    if (file_exists($app_conf_path)) {
                        $app_config = parse_ini_file($app_conf_path, true);
                        if (isset($app_config['Windows'])) {
                            $win_user = $app_config['Windows']['user'] ?? $win_user;
                            $win_pass = $app_config['Windows']['password'] ?? $win_pass;
                        }
                    }

                    $user_auth = $win_user . '%' . $win_pass;
                    $cmd = "net rpc shutdown -I " . escapeshellarg($ip) . " -U " . escapeshellarg($user_auth) . " -t 0 -f 2>&1";
                    @exec($cmd, $output, $return_var);

                    if ($return_var === 0) {
                        echo json_encode(['success' => true, 'new_state' => 'OFF']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Erreur RPC : ' . implode(' ', $output)]);
                    }
                }
                exit;
            }

            // --- CAS EXCLUSIF : ANDROID / FIRE TV ---
            if ($type === 'android') {
                if ($target_state === 'ON') {
                    $success = send_wake_on_lan($relay_or_mac);
                    if ($success) {
                        usleep(1500000);
                        @exec("adb connect " . escapeshellarg($ip));
                        @exec("adb -s " . escapeshellarg($ip) . " shell input keyevent 224");
                        echo json_encode(['success' => true, 'new_state' => 'ON']);
                    } else {
                        echo json_encode(['success' => false, 'message' => "Échec de l'allumage à distance Android (WOL)"]);
                    }
                } else {
                    if (run_cmds(["adb -s " . escapeshellarg($ip) . " shell input keyevent 223 2>&1"])) {
                        echo json_encode(['success' => true, 'new_state' => 'OFF']);
                    } else {
                        echo json_encode(['success' => false, 'message' => 'Échec de la commande ADB']);
                    }
                }
                exit;
            }

// --- CAS EXCLUSIF : OPENBEKEN (SÉCURISÉ) ---
            if (strpos($relay_or_mac, 'obk') === 0) {
                $safe_topic = escapeshellarg($relay_or_mac);
                $cmds = [];
                if ($target_state === 'OFF') {
                    $cmds[] = "mosquitto_pub $auth_part -t {$safe_topic}'/led_enableAll' -m '0' > /dev/null 2>&1";
                    $cmds[] = "mosquitto_pub $auth_part -t {$safe_topic}'/1/set' -m '0' > /dev/null 2>&1";
                } else {
                    $cmds[] = "mosquitto_pub $auth_part -t {$safe_topic}'/led_enableAll' -m '1' > /dev/null 2>&1";
                    $cmds[] = "mosquitto_pub $auth_part -t {$safe_topic}'/1/set' -m '100' > /dev/null 2>&1";
                }
                $cmds[] = "mosquitto_pub $auth_part -t {$safe_topic}'/0/set' -m '0' > /dev/null 2>&1";

                if (run_cmds($cmds)) {
                    echo json_encode(['success' => true, 'new_state' => $target_state]);
                } else {
                    echo json_encode(['success' => false, 'message' => 'Échec de la commande MQTT']);
                }
                exit;
            }


            // --- CAS TRADITIONNEL : MODULES TASMOTA RELAIS ---
            $relay_num = intval($relay_or_mac);
            if ($relay_num < 1) {
                echo json_encode(['success' => false, 'message' => 'Relais invalide']);
                exit;
            }

            $url = "http://{$ip}/cm?cmnd=Power{$relay_num}%20{$target_state}";
            $ctx = stream_context_create(['http' => ['timeout' => 2]]);
            $result = @file_get_contents($url, false, $ctx);

            if ($result !== false) {
                echo json_encode(['success' => true, 'new_state' => $target_state]);
            } else {
                echo json_encode(['success' => false, 'message' => 'Appareil injoignable']);
            }
            exit;
        }
    }
}

/**
 * Récupère le cache live de la RAM S.H.A.
 */
/**
 * Récupère le cache live de la RAM S.H.A. avec fusion des Dimmer de secours
 */
function get_sha_live_cache($cache_path = '/var/www/html/sha/data/sha_live.json') {
    $live_data = [];
    
    // 1. Lecture du cache Python standard
    if (file_exists($cache_path) && filesize($cache_path) > 0) {
        $live_data = json_decode(@file_get_contents($cache_path), true) ?? [];
    }
    
    // 2. 🐦‍🔥 FUSION DES ÉTATS PERSISTANTS DES DIMMERS A.S.H.E.S.
    $local_states_file = dirname($cache_path) . '/dimmer_states.json';
    if (file_exists($local_states_file)) {
        $local_states = json_decode(@file_get_contents($local_states_file), true) ?? [];
        foreach ($local_states as $device_ip => $brightness) {
            if (isset($live_data['devices'][$device_ip])) {
                // Si l'appareil existe déjà dans le cache live, on lui ajoute la clé brightness
                $live_data['devices'][$device_ip]['brightness'] = $brightness;
            }
            // Sinon il est hors ligne : ne pas l'inventer, la page l'affiche comme tel
        }
    }
    
    return $live_data;
}


    /**
     * Envoie un Magic Packet Wake-On-LAN en UDP Broadcast (Pure PHP)
     */
    function send_wake_on_lan($mac) {
    $mac = preg_replace('/[^0-9a-fA-F]/', '', $mac);
    if (strlen($mac) !== 12) return false;

    $hex_mac = pack('H*', $mac);
    $packet = str_repeat(chr(255), 6) . str_repeat($hex_mac, 16);

    $sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
    if ($sock) {
        // 🟢 ON ENVOIE EN UNICAST DIRECTEMENT AU PI (sur le port 9999)
        // Le NAT de Docker va laisser passer ce paquet sans broncher
        socket_sendto($sock, $packet, strlen($packet), 0, '192.168.0.10', 9999);
        socket_close($sock);
        return true;
    }
    return false;
}

/* =====================================================================
   ♨️ SOUS-SYSTÈME THERMIQUE A.S.H.E.S. (DOCKER QUEUE ENGINE)
   ===================================================================== */

/**
 * Intercepte les clics et dépose un fichier d'ordre pour le Worker Docker
 */
/**
 * Intercepte les clics AJAX et dépose un fichier d'ordre pour le Worker Docker
 */
/* function handle_heating_action() {
    $cmd_file = '/var/www/html/sha/data/heiz_cmd.json';

    // Interception des requêtes asynchrones AJAX
    if (isset($_GET['ajax_cmd'])) {
        $cmd = [
            'fct'       => trim($_GET['fct']),
            'id'        => trim($_GET['id']),
            'temp'      => isset($_GET['temp']) ? trim($_GET['temp']) : 'BOOST',
            'timestamp' => time()
        ];
        @file_put_contents($cmd_file, json_encode($cmd));
        
        // 🟩 ZONE MODIFIÉE : On jette le HTML généré par header.php pour ne pas polluer le JSON
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => 'Ordre transmis à la file Docker']);
        exit;
    }

    // Ordre de Hard Scan global
    if (isset($_GET['scan'])) {
        $cmd = [
            'fct'       => 'scan',
            'timestamp' => time()
        ];
        @file_put_contents($cmd_file, json_encode($cmd));
        header("Location: heiz.php?update=1");
        exit;
    }
} */

/* =====================================================================
   ♨️ SOUS-SYSTÈME THERMIQUE A.S.H.E.S. (CUBE 2 a-culfw & CUL QUEUE)
   ===================================================================== */

/**
 * Intercepte les clics AJAX et dépose un ticket d'ordre pour le Worker Python CUL
 */
function handle_heating_action() {
    $cmd_file = dirname(__DIR__) . '/data/heiz_cmd.json';

    // Climatisation Daikin : file d'ordres séparée, lue par daikin_daemon.py
    if (isset($_GET['ajax_cmd']) && strpos($_GET['id'] ?? '', 'klima_') === 0) {
        $ok = queue_daikin_command($_GET['fct'] ?? '', substr($_GET['id'], 6), $_GET['temp'] ?? '');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json');
        echo json_encode(['success' => $ok, 'message' => $ok ? 'Ordre transmis au démon Daikin' : 'Ordre Daikin refusé']);
        exit;
    }

    // Interception des requêtes asynchrones AJAX
    if (isset($_GET['ajax_cmd'])) {
        $cmd = [
            'fct'       => trim($_GET['fct']),
            'id'        => trim($_GET['id']),
            'temp'      => isset($_GET['temp']) ? trim($_GET['temp']) : 'BOOST',
            'timestamp' => time()
        ];
        @file_put_contents($cmd_file, json_encode($cmd, JSON_PRETTY_PRINT));
        
        // Nettoyage complet des tampons de sortie pour ne renvoyer que le JSON
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        
        header('Content-Type: application/json');
        echo json_encode(['success' => true, 'message' => 'Ordre transmis à la file CUL']);
        exit;
    }

    // Ordre de Hard Scan global (déclenche le polling radio de masse)
    if (isset($_GET['scan'])) {
        $cmd = [
            'fct'       => 'scan',
            'timestamp' => time()
        ];
        @file_put_contents($cmd_file, json_encode($cmd, JSON_PRETTY_PRINT));
        header("Location: heiz.php?update=1");
        exit;
    }
}

/**
 * Dépose un ordre pour daikin_daemon.py (un fichier par ordre, pour n'en perdre aucun)
 */
function queue_daikin_command($fct, $id, $value) {
    if (!in_array($fct, ['power', 'mode', 'temp'], true) || !preg_match('/^[0-9a-zA-Z-]+$/', $id)) {
        return false;
    }
    $file = dirname(__DIR__) . '/data/daikin_cmd_' . sprintf('%.6f', microtime(true)) . '_' . bin2hex(random_bytes(3)) . '.json';
    $cmd = ['fct' => $fct, 'id' => $id, 'value' => trim($value), 'timestamp' => time()];

    // Écriture puis renommage : le démon ne voit jamais un fichier incomplet
    return @file_put_contents($file . '.tmp', json_encode($cmd)) !== false && @rename($file . '.tmp', $file);
}

/**
 * Lit le cache JSON unifié généré en temps réel par le démon CUL (Cube 2 a-culfw)
 */
function get_maxcube_cul_live_data($json_path = null) {
    if ($json_path === null) {
        $json_path = dirname(__DIR__) . '/data/heiz_cul_out.json';
    }

    $fallback = [
        'system'  => [
            'duty_val'   => 0,
            'slots_val'  => 64,
            'duty_color' => 'var(--green)',
            'firmware'   => 'a-culfw 868MHz'
        ],
        'devices' => []
    ];

    if (!file_exists($json_path) || filesize($json_path) === 0) {
        return $fallback;
    }

    $data = json_decode(@file_get_contents($json_path), true);
    if (!is_array($data)) {
        return $fallback;
    }

    return array_replace_recursive($fallback, $data);
}

/**
 * Alias de compatibilité ascendante pour get_maxcube_live_data()
 */
function get_maxcube_live_data($json_path = null) {
    return get_maxcube_cul_live_data($json_path);
}
/* function get_maxcube_live_data($json_path = '/var/www/html/sha/data/heiz_out.json') {
    $fallback = [
        'system'  => ['duty_val' => 0, 'slots_val' => 50, 'duty_color' => 'var(--green)', 'next_fmt' => 'MAJ...'],
        'devices' => []
    ];

    if (!file_exists($json_path)) {
        return $fallback;
    }

    $data = json_decode(@file_get_contents($json_path), true);
    if (!$data) return $fallback;

    // Calcul du rafraîchissement restant basé sur l'âge réel du fichier JSON
    $next_up = (filemtime($json_path) + 300) - time();
    $data['system']['next_fmt'] = ($next_up > 0) ? sprintf("%02dm %02ds", floor($next_up/60), $next_up%60) : "MAJ...";

    return $data;
}
 */
/**
 * Lit tasks.json. Renvoie null si le fichier est illisible : il ne faut alors surtout pas l'écraser.
 */
function load_tasks($tasks_file) {
    if (!file_exists($tasks_file)) {
        // Fichier disparu alors que des sauvegardes existent : ce n'est pas une première utilisation
        return glob(dirname($tasks_file) . '/tasks_backups/tasks_*.json') ? null : [];
    }
    $tasks = json_decode((string)@file_get_contents($tasks_file), true);
    return is_array($tasks) ? $tasks : null;
}

/**
 * Sauvegarde l'ancienne version puis remplace tasks.json d'un seul coup
 */
function save_tasks($tasks_file, $tasks) {
    $json = json_encode($tasks, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;

    if (file_exists($tasks_file)) {
        $backup_dir = dirname($tasks_file) . '/tasks_backups';
        if (!is_dir($backup_dir) && !@mkdir($backup_dir, 0775)) return false;
        if (!@copy($tasks_file, $backup_dir . '/tasks_' . date('Ymd_His') . '_' . uniqid() . '.json')) return false;

        // On garde 30 jours de copies, et toujours au moins les 20 dernières
        foreach (array_slice(array_reverse(glob($backup_dir . '/tasks_*.json')), 20) as $old) {
            if (filemtime($old) < time() - 30 * 86400) @unlink($old);
        }
    }

    $tmp = $tasks_file . '.tmp';
    if (@file_put_contents($tmp, $json) !== strlen($json)) return false;
    @chmod($tmp, 0664);
    return @rename($tmp, $tasks_file);
}

// 1. core/functions.php : Migration de la logique métier et du CRUD
function handle_task_ajax_request($tasks_file, $post_data) {
    header('Content-Type: application/json');
    $fail = function($message) {
        echo json_encode(['success' => false, 'message' => $message]);
        exit;
    };

    // Verrou : deux modifications simultanées passent l'une après l'autre (libéré à la fin du script)
    $lock = @fopen($tasks_file . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) $fail('Fichier des tâches verrouillé, réessaie.');

    $tasks = load_tasks($tasks_file);
    if ($tasks === null) $fail("Fichier des tâches illisible : rien n'a été modifié. Copies de secours dans data/tasks_backups.");

    $action = $post_data['action'];
    $room = $post_data['room'] ?? '';
    
    // 🟩 FIX CRITIQUE : Utilisation de !empty() au lieu de ?? pour ignorer la chaîne vide "" envoyée par le modal JS
    $id = !empty($post_data['id']) ? trim($post_data['id']) : uniqid();

    if ($action === 'add' || ($action === 'edit' && isset($tasks[$room][$id]))) {
        $raw_freq = $post_data['freq'] ?? 1;
        $f_val = isset($post_data['freq_value']) ? max(1, (int)$post_data['freq_value']) : max(1, (int)$raw_freq);
        $f_unit = in_array($post_data['freq_unit'] ?? 'd', ['d', 'w', 'm']) ? $post_data['freq_unit'] : 'd';
        
        $f_days = $f_val;
        if ($f_unit === 'w') $f_days *= 7;
        if ($f_unit === 'm') $f_days *= 30;

        $last_done_ts = (!empty($post_data['last_done']) ? strtotime($post_data['last_done']) : false) ?: time();

        if ($action === 'add' || !isset($tasks[$room][$id])) {
            $tasks[$room][$id] = [
                'label' => trim($post_data['label']),
                'effort' => max(1, min(5, (int)$post_data['effort'])),
                'freq_value' => $f_val,
                'freq_unit' => $f_unit,
                'freq' => $f_days,
                'comment' => trim($post_data['comment'] ?? ''),
                'last_done' => $last_done_ts
            ];
        } else {
            if (isset($post_data['label'])) $tasks[$room][$id]['label'] = trim($post_data['label']);
            if (isset($post_data['effort'])) $tasks[$room][$id]['effort'] = max(1, min(5, (int)$post_data['effort']));
            if (isset($post_data['comment'])) $tasks[$room][$id]['comment'] = trim($post_data['comment']);
            $tasks[$room][$id]['freq_value'] = $f_val;
            $tasks[$room][$id]['freq_unit'] = $f_unit;
            $tasks[$room][$id]['freq'] = $f_days;
            $tasks[$room][$id]['last_done'] = $last_done_ts;
        }
    } elseif ($action === 'done' && isset($tasks[$room][$id])) {
        $tasks[$room][$id]['last_done'] = time();
    } elseif ($action === 'delete' && isset($tasks[$room][$id])) {
        unset($tasks[$room][$id]);
    } else {
        $fail('Tâche introuvable, recharge la page.');
    }

    if (!save_tasks($tasks_file, $tasks)) $fail("Enregistrement impossible : rien n'a été modifié.");
    echo json_encode(['success' => true]);
    exit;
}

/**
 * Objectifs du jour : les 2 petites tâches (1-2 étoiles) et la grosse (3-5 étoiles) les plus en retard.
 * S'il manque une catégorie, on complète avec les tâches restantes les plus en retard.
 */
function pick_daily_tasks($all_tasks) {
    $flat = [];
    foreach ($all_tasks as $room => $tasks) {
        foreach ($tasks as $id => $t) {
            $flat[] = [
                'room' => $room,
                'id' => $id,
                'label' => $t['label'],
                'effort' => (int)$t['effort'],
                'score' => get_task_score($t)
            ];
        }
    }
    usort($flat, fn($a, $b) => $a['score'] <=> $b['score']);

    // Les clés de $flat sont conservées : l'union (+) ne peut pas prendre deux fois la même tâche
    $small = array_filter($flat, fn($t) => $t['effort'] <= 2);
    $big = array_filter($flat, fn($t) => $t['effort'] >= 3);
    $picked = array_slice($small, 0, 2, true) + array_slice($big, 0, 1, true);
    return array_values(array_slice($picked + $flat, 0, 3, true));
}

/**
 * Pièce de home_structure.conf où se trouve un capteur (nom du module Netatmo ou nom MQTT d'une sonde).
 * Seule table à modifier quand une pièce change de nom. Un nom inconnu est renvoyé tel quel.
 */
function get_sensor_room($sensor_name) {
    $rooms = [
        'Station (Innen)' => 'Salle à manger',
        'Keller'          => 'Bureau',
        'WG'              => 'Véranda',
        'Schlafzimmer'    => 'Chambre',
        'Badezimmer'      => 'Salle de bain',
        'Wohnzimmer'      => 'Salon',
        'Kuche'           => 'Cuisine',
        'Flur'            => 'Couloir'
    ];
    return $rooms[$sensor_name] ?? $sensor_name;
}

/** Propreté d'une tâche en % : 100 juste après, 0 à l'échéance, négatif en retard */
function get_task_score(array $task) {
    $days = max(0, (time() - $task['last_done']) / 86400);
    return round(100 * (1 - $days / max(1, (float)($task['freq'] ?? 1))));
}

/** Classe CSS de la couleur d'un score de propreté */
function get_task_level($score) {
    if ($score <= 0) return 'level-bad';
    if ($score <= 25) return 'level-warn';
    if ($score <= 50) return 'level-mid';
    return 'level-good';
}

/**
 * Pièces avec chauffage, contact de fenêtre ou climatisation : nom => [icon, valves, windows, klimas].
 * valves et windows sont indexés par adresse radio. Les deux formes sont admises :
 * type|rf|label|icône, et cinq champs avec le label en quatrième position.
 */
function get_climate_rooms(array $rooms) {
    $result = [];
    foreach ($rooms as $name => $data) {
        if ($name === 'System' || $name === 'Defaults') continue;
        $room = ['icon' => $data['icon'] ?? '🔥', 'valves' => [], 'windows' => [], 'klimas' => []];

        // Ancienne clé heizung_id = "NOM|rf" ou "rf"
        $old_id = trim($data['heizung_id'] ?? '');
        if ($old_id !== '' && $old_id !== 'None') {
            $rf = strtolower(trim(explode('|', $old_id)[1] ?? $old_id));
            if ($rf !== '') $room['valves'][$rf] = ['label' => 'Thermostat ' . $name, 'icon' => '🔥'];
        }

        foreach ((array)($data['devices'] ?? []) as $device) {
            $parts = array_map('trim', explode('|', (string)$device));
            if (count($parts) < 2) continue;

            if ($parts[0] === 'heizung' || $parts[0] === 'fensterkontakt') {
                [$list, $label, $icon] = $parts[0] === 'heizung' ? ['valves', 'Thermostat ', '🔥'] : ['windows', 'Fenêtre ', '🪟'];
                $at = count($parts) >= 5 ? 3 : 2;
                $room[$list][strtolower($parts[1])] = ['label' => $parts[$at] ?? $label . $name, 'icon' => $parts[$at + 1] ?? $icon];
            } elseif ($parts[0] === 'klima') {
                // klima|ip|id_daikin|relais|label|icône : l'identifiant se reconnaît à son format, le relais est facultatif
                $uuids = preg_grep('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $parts);
                $id = $uuids ? strtolower(reset($uuids)) : $parts[1];
                $rest = array_values(array_diff_key($parts, $uuids, [0 => 1, 1 => 1]));
                $relay = count($rest) >= 3 || ($rest && ($rest[0] === '' || is_numeric($rest[0]))) ? array_shift($rest) : '1';
                $room['klimas'][] = ['id' => $id, 'relay' => $relay, 'label' => $rest[0] ?? 'Climatisation', 'icon' => $rest[1] ?? '❄️'];
            }
        }
        if ($room['valves'] || $room['windows'] || $room['klimas']) $result[$name] = $room;
    }
    return $result;
}

/** Âge lisible d'une mesure devenue trop ancienne, ou null si elle est récente (< 1 h) */
function format_age($timestamp) {
    $age = time() - (int)$timestamp;
    if ($age < 3600) return null;
    return $age < 86400 ? floor($age / 3600) . ' h' : floor($age / 86400) . ' j';
}

/** Durée lisible à partir de secondes : « 12 j 4 h », « 3 h 05 », « 8 min » */
function format_duration($seconds) {
    $minutes = intdiv((int)$seconds, 60);
    if ($minutes < 60) return $minutes . ' min';
    if ($minutes < 1440) return sprintf('%d h %02d', intdiv($minutes, 60), $minutes % 60);
    return intdiv($minutes, 1440) . ' j ' . intdiv($minutes % 1440, 60) . ' h';
}

/** Libellé et icône d'un code météo WMO (Open-Meteo) */
function get_wmo_weather_info($code) {
    if ($code === null) return ['label' => 'Indisponible', 'icon' => '☁️'];
    $code = (int)$code;
    switch ($code) {
        case 0: return ['label' => 'Dégagé', 'icon' => '☀️'];
        case 1: case 2: case 3: return ['label' => 'Nuageux', 'icon' => '🌤️'];
        case 45: case 48: return ['label' => 'Brouillard', 'icon' => '🌫️'];
        case 51: case 53: case 55:
        case 61: case 63: case 65:
        case 80: case 81: case 82: return ['label' => 'Pluie', 'icon' => '🌧️'];
        case 71: case 73: case 75:
        case 85: case 86: return ['label' => 'Neige', 'icon' => '❄️'];
        case 95: case 96: case 99: return ['label' => 'Orage', 'icon' => '⛈️'];
        default: return ['label' => 'Météo', 'icon' => '☁️'];
    }
}

/** Envoie un ordre radio ; renvoie false si le script échoue ou si la passerelle ne répond pas */
function send_shutter($master, $slave, $state) {
    exec(escapeshellarg(dirname(__DIR__) . '/scripts/senditgw433.py') . ' ' . escapeshellarg($master) . ' ' . escapeshellarg($slave) . ' ' . $state . ' 2>&1', $output, $code);
    if ($code !== 0) {
        error_log("sendst.php: $master $slave $state -> " . (end($output) ?: "code $code"));
    }
    return $code === 0;
}

/* =====================================================================
   🌐 RÉSEAU (router.php) : OpenWrt (ubus) et Zabbix (API), en lecture seule
   ===================================================================== */

/** Envoie plusieurs requêtes JSON en parallèle ; renvoie les réponses décodées (null en cas d'échec), mêmes clés */
function post_json_parallel(array $requests, $timeout = 4) {
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $key => $req) {
        $h = curl_init($req['url']);
        curl_setopt_array($h, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($req['body']),
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $req['headers'] ?? []),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        curl_multi_add_handle($multi, $h);
        $handles[$key] = $h;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) curl_multi_select($multi, 0.5);
    } while ($running && $status === CURLM_OK);

    $results = [];
    foreach ($handles as $key => $h) {
        $results[$key] = json_decode((string)curl_multi_getcontent($h), true);
        curl_multi_remove_handle($multi, $h);
        curl_close($h);
    }
    curl_multi_close($multi);
    return $results;
}

/** Interroge les routeurs OpenWrt. Une valeur "hints" à null signifie que le routeur n'a pas répondu. */
function fetch_openwrt(array $router_ips, $user, $password) {
    $ubus = fn($ip, $sid, $object, $method, $args) => [
        'url'  => "http://$ip/ubus",
        'body' => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'call', 'params' => [$sid, $object, $method, $args ?: new stdClass()]]
    ];

    $logins = [];
    foreach ($router_ips as $ip) {
        $logins[$ip] = $ubus($ip, str_repeat('0', 32), 'session', 'login', ['username' => $user, 'password' => $password]);
    }

    $calls = [];
    $routers = [];
    foreach (post_json_parallel($logins) as $ip => $res) {
        $sid = $res['result'][1]['ubus_rpc_session'] ?? null;
        $routers[$ip] = ['reachable' => $res !== null, 'login' => $sid !== null, 'hints' => null, 'leases' => [], 'wifi' => [], 'system' => []];
        if ($sid === null) continue;
        $calls["$ip|hints"]  = $ubus($ip, $sid, 'luci-rpc', 'getHostHints', []);
        $calls["$ip|board"]  = $ubus($ip, $sid, 'system', 'board', []);
        // Uptime, charge et mémoire : refusé tant que le compte n'a pas le droit system.info sur le routeur
        $calls["$ip|info"]   = $ubus($ip, $sid, 'system', 'info', []);
        $calls["$ip|leases"] = $ubus($ip, $sid, 'luci-rpc', 'getDHCPLeases', []);
        // Plage DHCP : seulement sur le routeur principal, le seul serveur DHCP
        if ($ip === $router_ips[0]) $calls["$ip|dhcp"] = $ubus($ip, $sid, 'uci', 'get', ['config' => 'dhcp', 'section' => 'lan']);
        foreach (['phy0-ap0', 'phy1-ap0'] as $ap) {
            $calls["$ip|$ap"] = $ubus($ip, $sid, "hostapd.$ap", 'get_clients', []);
        }
    }

    foreach (post_json_parallel($calls) as $key => $res) {
        [$ip, $what] = explode('|', $key);
        $data = $res['result'][1] ?? null;
        if (!is_array($data)) continue;
        if ($what === 'hints') {
            $routers[$ip]['hints'] = $data;
        } elseif ($what === 'board') {
            $routers[$ip]['system'] += [
                'model'   => $data['model'] ?? '',
                'version' => $data['release']['version'] ?? '',
                // OpenWrt ne donne pas le nombre de processeurs, auquel la charge se compare : il dépend de la puce
                'cpus'    => ['MT7621' => 4, 'QCA9533' => 1][preg_match('/MT7621|QCA9533/', $data['system'] ?? '', $chip) ? $chip[0] : ''] ?? null
            ];
        } elseif ($what === 'info') {
            $memory = $data['memory'] ?? [];
            $routers[$ip]['system'] += [
                'uptime' => $data['uptime'] ?? null,
                'load'   => isset($data['load']) ? array_map(fn($l) => round($l / 65536, 2), $data['load']) : null,
                'memory' => !empty($memory['total']) ? round(100 * (1 - ($memory['available'] ?? $memory['free'] ?? 0) / $memory['total'])) : null
            ];
        } elseif ($what === 'leases') {
            $routers[$ip]['leases'] = $data['dhcp_leases'] ?? [];
        } elseif ($what === 'dhcp') {
            $start = (int)($data['values']['start'] ?? 0);
            $limit = (int)($data['values']['limit'] ?? 0);
            if ($start > 0 && $limit > 0) $routers[$ip]['dhcp_range'] = [$start, min(254, $start + $limit - 1)];
        } else {
            foreach ($data['clients'] ?? [] as $mac => $client) {
                $routers[$ip]['wifi'][strtoupper($mac)] = [
                    'signal' => $client['signal'] ?? null,
                    'band'   => ($data['freq'] ?? 0) >= 5000 ? '5 GHz' : '2,4 GHz'
                ];
            }
        }
    }
    return $routers;
}

/** Hôtes surveillés par Zabbix, par IP : online (true/false/null), ping en ms, alertes, critical (groupe Critique). "error" explique une absence de données. flood : niveau de crue (value, time). */
function fetch_zabbix($token, $server_ip = '') {
    $api = fn($method, $params) => [
        'url'     => 'http://zabbix-web:8080/api_jsonrpc.php',
        'headers' => ['Authorization: Bearer ' . $token],
        'body'    => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]
    ];
    $res = post_json_parallel([
        'hosts'    => $api('host.get', ['output' => ['hostid', 'name'], 'selectInterfaces' => ['ip', 'available'], 'selectHostGroups' => ['name'], 'filter' => ['status' => 0]]),
        'items'    => $api('item.get', ['output' => ['hostid', 'key_', 'lastvalue', 'lastclock'], 'search' => ['key_' => ['icmpping', 'ncalexa.sh']], 'searchByAny' => true, 'startSearch' => true, 'monitored' => true]),
        'triggers' => $api('trigger.get', ['output' => ['description'], 'expandDescription' => true, 'filter' => ['value' => 1], 'monitored' => true, 'skipDependent' => true, 'selectHosts' => ['hostid'], 'selectItems' => ['lastclock']]),
        // Station de mesure lue par testhochwasser.sh ; le paramètre 4 est son classement en toutes lettres
        'flood'    => $api('item.get', ['output' => ['lastvalue', 'lastclock'], 'search' => ['key_' => 'testhochwasser.sh["4"]'], 'startSearch' => true, 'monitored' => true])
    ]);

    if (!is_array($res['hosts'])) return ['error' => 'Zabbix ne répond pas', 'hosts' => []];
    if (isset($res['hosts']['error'])) return ['error' => 'Zabbix refuse le jeton', 'hosts' => []];
    if (empty($res['hosts']['result'])) return ['error' => "Zabbix ne montre aucun hôte : droit de lecture à donner à l'utilisateur ashes", 'hosts' => []];

    $ping = [];
    foreach ($res['items']['result'] ?? [] as $item) {
        // Une mesure de plus de 15 minutes ne dit plus rien de l'état actuel
        if (time() - (int)$item['lastclock'] > 900) continue;
        $metric = strtok($item['key_'], '[');
        // Les Echo ne répondent pas au ping : ncalexa.sh teste leur port à la place
        if (in_array($metric, ['icmpping', 'ncalexa.sh'], true)) $ping[$item['hostid']]['up'] = (float)$item['lastvalue'] > 0;
        if ($metric === 'icmppingsec') $ping[$item['hostid']]['ms'] = round((float)$item['lastvalue'] * 1000, 1);
    }
    $alerts = [];
    foreach ($res['triggers']['result'] ?? [] as $trigger) {
        // Une alerte dont les mesures se sont arrêtées reste active dans Zabbix : elle ne dit plus rien
        if (time() - (int)max([0, ...array_column($trigger['items'] ?? [], 'lastclock')]) > 86400) continue;
        foreach ($trigger['hosts'] ?? [] as $host) $alerts[$host['hostid']][] = $trigger['description'];
    }

    $hosts = [];
    foreach ($res['hosts']['result'] as $host) {
        $id = $host['hostid'];
        foreach ($host['interfaces'] ?? [] as $if) {
            // Zabbix se surveille lui-même par 127.0.0.1 : c'est le serveur
            if (strpos($if['ip'], '127.') === 0) $if['ip'] = $server_ip;
            // Seulement le réseau de la maison (Zabbix surveille aussi 8.8.8.8)
            if (strpos($if['ip'], '192.168.') !== 0) continue;
            $by_interface = ['1' => true, '2' => false][(string)$if['available']] ?? null;
            $online = $ping[$id]['up'] ?? $by_interface;
            $hosts[$if['ip']] = [
                'name'   => $host['name'],
                'online' => $online,
                'ms'     => $online ? ($ping[$id]['ms'] ?? null) : null,
                'alerts' => array_values(array_unique($alerts[$id] ?? [])),
                // Même groupe que CRITICAL_GROUP dans sha_monitor.py, qui envoie les notifications
                'critical' => in_array('Critique', array_column($host['hostgroups'] ?? [], 'name'), true)
            ];
        }
    }
    $flood = $res['flood']['result'][0] ?? null;
    return ['error' => null, 'hosts' => $hosts, 'flood' => $flood ? ['value' => $flood['lastvalue'], 'time' => (int)$flood['lastclock']] : null];
}

/** Données brutes du réseau, gardées 60 s : la page se rafraîchit toutes les 10 s */
function get_network_raw(array $router_ips, $server_ip = '') {
    $cache_file = dirname(__DIR__) . '/data/network_cache.json';
    $old = file_exists($cache_file) ? json_decode((string)@file_get_contents($cache_file), true) : null;
    if (is_array($old) && time() - ($old['time'] ?? 0) < 60) return $old;

    $conf = @parse_ini_file(dirname(__DIR__) . '/config/app.conf', true) ?: [];
    $raw = [
        'time'    => time(),
        'routers' => fetch_openwrt($router_ips, $conf['openwrt']['username'] ?? '', $conf['openwrt']['password'] ?? ''),
        'zabbix'  => fetch_zabbix($conf['zabbix']['api_token'] ?? '', $server_ip)
    ];
    $tmp = $cache_file . '.' . uniqid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($raw)) !== false) @rename($tmp, $cache_file);
    return $raw;
}

/** Noms donnés aux appareils dans home_structure.conf, par IP : "Cuisine : Frigo" */
function get_config_labels_by_ip(array $rooms) {
    $labels = [];
    foreach ($rooms as $room => $data) {
        if (in_array($room, ['System', 'Defaults']) || !is_array($data)) continue;
        foreach (array_merge((array)($data['devices'] ?? []), (array)($data['pcs'] ?? [])) as $dev) {
            $parts = array_map('trim', explode('|', (string)$dev));
            $ip = $parts[1] ?? '';
            $label = $parts[$parts[0] === 'klima' ? 4 : 3] ?? '';
            if ($label !== '' && filter_var($ip, FILTER_VALIDATE_IP)) $labels[$ip][$room][] = $label;
        }
    }
    return array_map(function($by_room) {
        $texts = [];
        foreach ($by_room as $room => $names) $texts[] = $room . ' : ' . implode(', ', array_unique($names));
        return implode(' · ', $texts);
    }, $labels);
}

/**
 * Liste des appareils du réseau avec leur statut : online, offline ou unknown.
 * En ligne = preuve directe (Wi-Fi connecté, message MQTT récent, routeur qui répond, ping Zabbix).
 * Sans preuve ni avis de Zabbix, le statut reste inconnu : le routeur ne voit pas si un appareil câblé est éteint.
 */
function build_network_devices(array $raw, array $rooms, array $live_devices) {
    $clean = fn($name) => preg_replace('/\.lan$/i', '', trim((string)$name));
    $devices = [];

    foreach ($raw['routers'] as $router_ip => $router) {
        $is_main = $router_ip === array_key_first($raw['routers']);
        foreach ($router['hints'] ?? [] as $mac => $hint) {
            $mac = strtoupper($mac);
            $ips = array_values(array_filter($hint['ipaddrs'] ?? [], fn($ip) => strpos($ip, '192.168.') === 0));
            // Les autres routeurs ne servent qu'à compléter un nom ou une IP qui manque au principal
            if (!$is_main && !isset($devices[$mac])) continue;
            $d = $devices[$mac] ?? ['mac' => $mac, 'ips' => [], 'name' => '', 'ipv6' => false];
            $d['ips'] = $d['ips'] ?: $ips;
            $d['name'] = $d['name'] ?: $clean($hint['name'] ?? '');
            $d['ipv6'] = $d['ipv6'] || ($is_main && !empty($hint['ip6addrs']));
            $devices[$mac] = $d;
        }
        foreach ($router['leases'] as $lease) {
            $mac = strtoupper($lease['macaddr'] ?? '');
            if ($mac === '') continue;
            $d = $devices[$mac] ?? ['mac' => $mac, 'ips' => [], 'name' => '', 'ipv6' => false];
            $d['ips'] = $d['ips'] ?: [$lease['ipaddr']];
            $d['name'] = $d['name'] ?: $clean($lease['hostname'] ?? '');
            $d['lease'] = true;
            $devices[$mac] = $d;
        }
    }
    foreach ($raw['routers'] as $router_ip => $router) {
        foreach ($router['wifi'] as $mac => $wifi) {
            $devices[$mac] = $devices[$mac] ?? ['mac' => $mac, 'ips' => [], 'name' => '', 'ipv6' => false];
            // Un appareil qui change de borne peut apparaître deux fois : on garde le meilleur signal
            if (($devices[$mac]['wifi']['signal'] ?? -999) < ($wifi['signal'] ?? -998)) {
                $devices[$mac]['wifi'] = $wifi + ['router' => $router_ip];
            }
        }
    }

    // Hôtes de Zabbix absents du routeur ; s'il connaît leur nom sans IP, c'est le même appareil
    $known_ips = array_merge([], ...array_values(array_column($devices, 'ips')));
    $simplify = fn($name) => preg_replace('/[^a-z0-9]/', '', strtolower($name));
    $no_ip_names = [];
    foreach ($devices as $key => $d) {
        if (!$d['ips'] && $d['name'] !== '') $no_ip_names[$simplify($d['name'])] = $key;
    }
    foreach ($raw['zabbix']['hosts'] as $ip => $host) {
        if (in_array($ip, $known_ips, true)) continue;
        $same = $no_ip_names[$simplify($host['name'])] ?? null;
        if ($same !== null) {
            $devices[$same]['ips'] = [$ip];
        } else {
            $devices["zabbix-$ip"] = ['mac' => '', 'ips' => [$ip], 'name' => $host['name'], 'ipv6' => false];
        }
    }

    $labels = get_config_labels_by_ip($rooms);
    // Prises, lumières et climatisations donnent signe de vie en continu : leur silence veut dire hors ligne
    $talkative_ips = [];
    // PC et Fire TV : le cache date leur entrée à chaque passage, même éteints ; seul le ping de Zabbix compte
    $ping_only_ips = [];
    foreach ($rooms as $data) {
        foreach (array_merge((array)($data['devices'] ?? []), (array)($data['pcs'] ?? [])) as $dev) {
            $parts = array_map('trim', explode('|', (string)$dev));
            if (in_array($parts[0], ['socket', 'light', 'light_p', 'klima'], true)) $talkative_ips[$parts[1] ?? ''] = true;
            if (in_array($parts[0], ['pc', 'android'], true)) $ping_only_ips[$parts[1] ?? ''] = true;
        }
    }
    $list = [];
    foreach ($devices as $d) {
        // Traces sans nom, sans IP et sans Wi-Fi : rien d'utile à montrer
        if (!$d['ips'] && $d['name'] === '' && empty($d['wifi'])) continue;

        $d += ['wifi' => null, 'zabbix' => null, 'label' => ''];
        $router_ok = false;
        $mqtt_ok = false;
        $silent = false;
        foreach ($d['ips'] as $ip) {
            // Le serveur qui affiche cette page est forcément en ligne
            $router_ok = $router_ok || $ip === ($rooms['System']['ip_Serveur_1'] ?? null);
            $silent = $silent || isset($talkative_ips[$ip]);
            $d['zabbix'] = $d['zabbix'] ?? ($raw['zabbix']['hosts'][$ip] ?? null);
            $d['label'] = $d['label'] ?: ($labels[$ip] ?? '');
            $router_ok = $router_ok || !empty($raw['routers'][$ip]['reachable']);
            $recent = abs(time() - ($live_devices[$ip]['last_seen'] ?? 0)) < 600;
            $mqtt_ok = $mqtt_ok || ($recent && !isset($ping_only_ips[$ip]));
        }
        $zabbix_online = $d['zabbix']['online'] ?? null;

        if ($d['wifi'] || $router_ok || $mqtt_ok || $zabbix_online === true) {
            $d['status'] = 'online';
        } elseif ($zabbix_online === false || $silent || (!$d['ips'] && !$d['ipv6'])) {
            // Sans aucune adresse, le routeur connaît seulement son nom : il n'est pas sur le réseau
            $d['status'] = 'offline';
        } else {
            $d['status'] = 'unknown';
        }
        // Le nom choisi dans Zabbix passe avant celui du routeur, sauf si l'hôte y porte seulement son IP
        $zabbix_name = $d['zabbix']['name'] ?? '';
        if ($zabbix_name !== '' && ($d['name'] === '' || !filter_var($zabbix_name, FILTER_VALIDATE_IP))) $d['name'] = $clean($zabbix_name);
        $list[] = $d;
    }

    usort($list, fn($a, $b) => [empty($a['ips']), ip2long($a['ips'][0] ?? '0.0.0.0'), $a['name'], $a['mac']]
                           <=> [empty($b['ips']), ip2long($b['ips'][0] ?? '0.0.0.0'), $b['name'], $b['mac']]);
    return $list;
}

/**
 * Adresses libres dans la plage DHCP du routeur principal : taille de la plage moins les adresses des appareils en ligne.
 * Renvoie null si le routeur ne donne pas sa plage.
 */
function count_free_ips(array $raw, array $devices) {
    $main_ip = (string)array_key_first($raw['routers']);
    $range = $raw['routers'][$main_ip]['dhcp_range'] ?? null;
    if (!$range) return null;

    $subnet = substr($main_ip, 0, strrpos($main_ip, '.') + 1);
    $used = [];
    foreach ($devices as $d) {
        if ($d['status'] !== 'online') continue;
        foreach ($d['ips'] as $ip) {
            $last = (int)substr($ip, strrpos($ip, '.') + 1);
            if (strpos($ip, $subnet) === 0 && $last >= $range[0] && $last <= $range[1]) $used[$last] = true;
        }
    }
    return ['free' => $range[1] - $range[0] + 1 - count($used), 'range' => $range];
}

/**
 * Retire les appareils partis depuis plus de $max_days jours : les routeurs gardent leur trace sans dire
 * quand ils les ont vus, donc la date est notée ici, par MAC. Un bail DHCP en cours compte comme un passage.
 * Les appareils connus de Zabbix ou de home_structure.conf restent toujours affichés.
 */
function forget_absent_devices(array $devices, $max_days = 7, $seen_file = null) {
    $seen_file = $seen_file ?? dirname(__DIR__) . '/data/network_seen.json';
    $old = file_exists($seen_file) ? json_decode((string)@file_get_contents($seen_file), true) : null;
    $old = is_array($old) ? $old : [];
    $seen = $old;
    $now = time();
    $kept = [];

    foreach ($devices as $d) {
        $mac = $d['mac'];
        if ($mac !== '') {
            $present = $d['status'] === 'online' || !empty($d['lease']);
            // Précision de 10 minutes, pour ne pas réécrire le fichier à chaque rafraîchissement
            if (!isset($seen[$mac]) || ($present && $now - $seen[$mac] > 600)) $seen[$mac] = $now;
            $known = $d['zabbix'] || $d['label'] !== '';
            // Bail expiré, aucun signe de vie, et pas de nom ou pas d'IPv4 : simple trace dans la mémoire du routeur.
            // Un appareil nommé garde son délai : certains, en IP fixe, sont présents sans bail.
            $is_trace = $d['name'] === '' || !$d['ips'];
            if (!$present && !$known && ($is_trace || $now - $seen[$mac] > $max_days * 86400)) continue;
        }
        $kept[] = $d;
    }

    // Les MAC que les routeurs ont oubliées aussi ne servent plus après un mois
    $listed = array_flip(array_column($devices, 'mac'));
    $seen = array_filter($seen, fn($time, $mac) => isset($listed[$mac]) || $now - $time < 30 * 86400, ARRAY_FILTER_USE_BOTH);
    if ($seen !== $old) {
        $tmp = $seen_file . '.' . uniqid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($seen)) !== false) @rename($tmp, $seen_file);
    }
    return $kept;
}

/** Identifiant d'un appareil pour l'acquittement : sa MAC, ou son IP si elle est inconnue */
function network_ack_key(array $device) {
    return $device['mac'] !== '' ? $device['mac'] : ($device['ips'][0] ?? '');
}

/**
 * Modifie les acquittements (identifiant => date) sous verrou et renvoie la nouvelle liste.
 * Renvoie null, sans rien écrire, si le fichier est illisible ou l'enregistrement impossible.
 */
function update_network_acks(callable $change) {
    $file = dirname(__DIR__) . '/data/network_ack.json';
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) return null;

    $old = file_exists($file) ? json_decode((string)@file_get_contents($file), true) : [];
    if (!is_array($old)) return null;
    $new = $change($old);
    if ($new === $old) return $old;

    $tmp = $file . '.tmp';
    $json = json_encode($new, JSON_PRETTY_PRINT);
    if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $file)) return null;
    return $new;
}

/** Acquittements en cours ; celui d'un appareil revenu en ligne est effacé, sa prochaine panne sera donc signalée */
function get_network_acks(array $devices) {
    $online = [];
    foreach ($devices as $d) {
        if ($d['status'] === 'online') $online[network_ack_key($d)] = true;
    }
    return update_network_acks(fn($acks) => array_diff_key($acks, $online)) ?? [];
}

/** Requête AJAX de router.php : acquitte un appareil hors ligne (ack) ou annule l'acquittement (unack) */
function handle_network_ack_request(array $post_data) {
    header('Content-Type: application/json');
    $action = $post_data['action'] ?? '';
    $key = is_string($post_data['key'] ?? null) ? $post_data['key'] : '';
    $valid_key = filter_var($key, FILTER_VALIDATE_MAC) || filter_var($key, FILTER_VALIDATE_IP);

    if (!$valid_key || !in_array($action, ['ack', 'unack'], true)) {
        echo json_encode(['success' => false, 'message' => 'Paramètres invalides']);
        exit;
    }
    $saved = update_network_acks(function($acks) use ($action, $key) {
        if ($action === 'ack') $acks[$key] = time(); else unset($acks[$key]);
        return $acks;
    });
    echo json_encode($saved === null ? ['success' => false, 'message' => 'Enregistrement impossible'] : ['success' => true]);
    exit;
}

/* =====================================================================
   🧩 DONNÉES ET LIGNES COMMUNES À L'ACCUEIL (index.php) ET AUX PAGES
   ===================================================================== */

/** Contenu d'un fichier JSON de data/ ; tableau vide s'il manque ou s'il est illisible */
function read_data($name) {
    $data = json_decode((string)@file_get_contents(dirname(__DIR__) . '/data/' . $name), true);
    return is_array($data) ? $data : [];
}

/** Échappe un texte pour le HTML, attributs compris */
function esc($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES);
}

/** Une entrée du cache live ne vaut plus rien après 10 minutes */
function is_recent($device) {
    return $device !== null && abs(time() - ($device['last_seen'] ?? 0)) < 600;
}

// --- Prises et lumières (steckdose.php) ---

/** Appareils commutables par pièce, avec leur état : nom => [icon, wide, active, devices] */
function get_switch_rooms(array $rooms, array $live_devices) {
    $defaults = $rooms['Defaults'] ?? [];
    $result = [];
    foreach ($rooms as $name => $data) {
        if ($name === 'System' || $name === 'Defaults') continue;
        $devices = [];
        foreach (array_merge($data['devices'] ?? [], $data['pcs'] ?? []) as $dev) {
            $parts = explode('|', $dev);
            if (count($parts) < 4) continue;
            [$type, $ip, $relay, $label] = $parts;
            $option = trim($parts[5] ?? '');
            // no_relay : appareil seulement mesuré
            if ($option === 'no_relay' || !in_array($type, ['socket', 'light', 'light_p', 'pc', 'android'])) continue;

            $live = $live_devices[$ip] ?? null;
            $state = 'OFF';
            if ($type === 'pc' || $type === 'android') {
                $offline = $live === null;
                if (!$offline) $state = strtoupper($live['state'] ?? 'OFF');
            } else {
                $offline = !is_recent($live);
                // État réel du relais, même à 0 W ; à défaut, déduit de la puissance
                if (!$offline) $state = isset($live['channel_states'][$relay]) ? strtoupper($live['channel_states'][$relay]) : (($live['power'] ?? 0) > 1.0 ? 'ON' : 'OFF');
            }
            $devices[] = [
                'type' => $type, 'ip' => $ip, 'relay' => $relay, 'label' => $label,
                'icon' => $parts[4] ?? ($defaults[$type === 'light_p' ? 'light' : $type] ?? '💡'),
                'state' => $state, 'offline' => $offline,
                'dimmable' => in_array('dimmable', array_map(fn($p) => strtolower(trim($p)), $parts), true),
                // dimmer : valeur réelle (MQTT) ; brightness : dernière valeur envoyée par le site
                'dimmer' => (int)($live['dimmer'] ?? $live['brightness'] ?? 100),
                'mqtt_name' => $option === 'dimmable' ? '' : $option
            ];
        }
        if (!$devices) continue;
        $result[$name] = [
            'icon' => $data['icon'] ?? '🏠', 'wide' => !empty($data['wide_display']), 'devices' => $devices,
            'active' => count(array_filter($devices, fn($d) => !$d['offline'] && $d['state'] === 'ON'))
        ];
    }
    return $result;
}

/** Ligne d'un appareil commutable ; $power : sa puissance en W si elle est mesurée */
function render_switch_row(array $d, $power = null) {
    $on = $d['state'] === 'ON';
    $label = esc($d['label']);
    $class = 'device' . ($power !== null && !$d['offline'] && round($power) > 0 ? ' powered' : '') . ($d['offline'] ? ' offline' : ($on ? ' on' : ''));
    $html = '<li class="' . $class . '"><span class="device-icon" aria-hidden="true">' . $d['icon'] . '</span><span class="device-name">' . $label . '</span>';
    if ($d['offline']) {
        $html .= '<span class="offline-tag">Hors ligne</span>';
    } elseif ($d['dimmable']) {
        // Toujours présent : le CSS ne le montre que si l'appareil est allumé
        $html .= '<span class="dimmer"><input type="range" min="0" max="100" value="' . $d['dimmer'] . '" class="dimmer-range" aria-label="Intensité ' . $label . '" oninput="this.nextElementSibling.innerText = this.value + \'%\'" onchange="sendOBKDimmer(\'' . $d['ip'] . '\', \'dimmer\', this.value)"><span class="dimmer-percent">' . $d['dimmer'] . '%</span></span>';
    }
    if ($power !== null && !$d['offline']) $html .= '<span class="device-power">' . round($power) . ' <small>W</small></span>';
    return $html . '<button type="button" class="switch" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '" aria-label="' . $label . '"' . ($d['offline'] ? ' disabled' : '')
        . ' data-type="' . $d['type'] . '" data-ip="' . $d['ip'] . '" data-relay="' . $d['relay'] . '" data-mqtt="' . $d['mqtt_name'] . '" data-state="' . $d['state'] . '" data-label="' . $label . '"></button></li>';
}

/** Pastille « 🔥 2 actifs », tenue à jour par updateRoomBadge() dans functions.js : mêmes textes */
function render_active_badge($count) {
    return '<span class="badge badge-ember badge-active' . ($count ? '' : ' badge-none') . '">' . ($count ? "🔥 $count actif" . ($count > 1 ? 's' : '') : 'Inactif') . '</span>';
}

/** Bouton du mode Gaming. La Fire TV n'est pas prise en compte : son état n'est pas lisible sans adb. */
function render_gaming_button(array $switch_rooms) {
    $states = array_column(array_merge([], ...array_column($switch_rooms, 'devices')), 'state', 'label');
    $is_on = fn($label) => ($states[$label] ?? 'OFF') === 'ON';
    $devices = ['PC Raf', 'PC Écrans', 'Lumière gaming Raf'];
    $count = count(array_filter($devices, $is_on));
    // [texte affiché, valeur de aria-pressed dont dépend la couleur]
    [$mode, $pressed] = match (true) {
        $count === 0                                                    => ['🌑 INACTIF', 'false'],
        $count === count($devices) && !$is_on('Lumière bureau Raf')     => ['🔥 ACTIF', 'true'],
        default                                                         => ['🌗 PARTIEL', 'mixed']
    };
    // Même repère que SCENARIOS.gaming.marker dans functions.js : décide de l'effet du clic
    $hint = $is_on('Lumière gaming Raf') ? 'Cliquer pour arrêter' : 'Cliquer pour démarrer';
    return '<button type="button" class="action-card" id="scenario-gaming" onclick="runScenario(\'gaming\')" aria-pressed="' . $pressed . '"><b>🎮 Gaming</b> <span class="action-mode">' . $mode . '</span> <small>' . $hint . '</small></button>';
}

// --- Volets (rolladen.php) ---

/** Volets par pièce : nom => [[master, slave, label], …], depuis shutter= et les devices « shutter| » */
function get_shutter_rooms(array $rooms) {
    $result = [];
    foreach ($rooms as $name => $data) {
        if ($name === 'System' || $name === 'Defaults') continue;
        $lines = (array)($data['shutter'] ?? []);
        foreach ($data['devices'] ?? [] as $dev) {
            if (strpos($dev, 'shutter|') === 0) $lines[] = substr($dev, strlen('shutter|'));
        }
        foreach ($lines as $line) {
            $parts = explode('|', $line);
            if (count($parts) >= 2) $result[$name][] = ['master' => $parts[0], 'slave' => $parts[1], 'label' => $parts[2] ?? 'Volet'];
        }
    }
    return $result;
}

/** Boutons d'un volet ; $before : icône et nom de la ligne */
function render_shutter_row(array $s, $before) {
    $html = '<li class="device">' . $before;
    foreach (['off' => ['Ouvrir', '▲'], 'on' => ['Fermer', '▼']] as $state => [$verb, $arrow]) {
        $html .= ' <button type="button" class="device-btn" onclick="sendRoll(\'' . esc($s['master']) . "', '" . esc($s['slave']) . "', '$state', this)\" aria-label=\"$verb : " . esc($s['label']) . "\">$arrow $verb</button>";
    }
    return $html . '</li>';
}

// --- Météo et températures (weather.php) ---

/** Prévisions Open-Meteo, gardées 15 min : temp, wind, humidity, info, age et hours (heure actuelle en premier) */
function get_weather_forecast() {
    $cache_file = dirname(__DIR__) . '/data/openmeteo_cache.json';
    // Après un échec, on attend 2 minutes avant de réessayer pour ne pas ralentir chaque affichage
    $fail_file = dirname(__DIR__) . '/data/openmeteo_fail';
    $is_newer = fn($file, $seconds) => file_exists($file) && time() - filemtime($file) < $seconds;
    if (!$is_newer($cache_file, 900) && !$is_newer($fail_file, 120)) {
        $location = (@parse_ini_file(dirname(__DIR__) . '/config/app.conf', true) ?: [])['location'] ?? [];
        $lat = trim($location['lat'] ?? '', '"\' ') ?: 53.55; // à défaut, Hambourg
        $lon = trim($location['lon'] ?? '', '"\' ') ?: 10.0;
        $url = "https://api.open-meteo.com/v1/forecast?latitude={$lat}&longitude={$lon}&current_weather=true&hourly=temperature_2m,relative_humidity_2m,weathercode&timezone=Europe%2FBerlin&forecast_days=2";
        $json = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 3]]));
        @file_put_contents($json ? $cache_file : $fail_file, (string)$json);
    }

    $api = read_data('openmeteo_cache.json');
    $now = $api['current_weather'] ?? [];
    $berlin = new DateTimeZone('Europe/Berlin');
    $hourly = $api['hourly'] ?? [];
    $first = array_search((new DateTime('now', $berlin))->format('Y-m-d\TH:00'), $hourly['time'] ?? [], true);
    $hours = [];
    for ($i = $first; $first !== false && isset($hourly['time'][$i]); $i++) {
        $code = $hourly['weathercode'][$i] ?? null;
        $hours[] = ['time' => substr($hourly['time'][$i], 11), 'temp' => $hourly['temperature_2m'][$i] ?? null, 'code' => $code, 'info' => get_wmo_weather_info($code)];
    }
    return [
        'temp'     => $now['temperature'] ?? null,
        'wind'     => $now['windspeed'] ?? null,
        'humidity' => $first === false ? null : ($hourly['relative_humidity_2m'][$first] ?? null),
        'info'     => get_wmo_weather_info($now['weathercode'] ?? null),
        'age'      => isset($now['time']) ? format_age((new DateTime($now['time'], $berlin))->getTimestamp()) : null,
        'hours'    => $hours
    ];
}

/** Température à une décimale, ou -- */
function format_temp($value) {
    return is_numeric($value) ? number_format($value, 1, '.', '') : '--';
}

/** Temps actuel et prévisions des 4 prochaines heures */
function render_forecast(array $f) {
    $html = '<div class="weather-now"><div class="reading">' . format_temp($f['temp']) . '<span>°C</span></div><div class="chip-list">'
        . '<span class="chip"><i>' . $f['info']['icon'] . '</i> ' . $f['info']['label'] . '</span>'
        . '<span class="chip"><i>💧</i> Humidité ' . ($f['humidity'] ?? '--') . ' %</span>'
        . '<span class="chip"><i>💨</i> Vent ' . ($f['wind'] === null ? '--' : round($f['wind'], 1)) . ' km/h</span></div><div class="forecast-grid">';
    for ($i = 1; $i <= 4; $i++) {
        $hour = $f['hours'][$i] ?? ['time' => date('H:00', strtotime("+$i hour")), 'temp' => null, 'info' => get_wmo_weather_info(null)];
        $html .= '<div class="forecast-item"><div class="forecast-time">' . $hour['time'] . '</div><div class="forecast-icon">' . $hour['info']['icon'] . '</div><div class="forecast-temp">' . format_temp($hour['temp']) . '°</div></div>';
    }
    return $html . '</div></div>';
}

/**
 * Sondes regroupées par pièce (Netatmo, Tasmota de la salle de bain, Govee) : nom => [outdoor, temp, delta, sensors].
 * La station extérieure a la clé « Aussen » et vient en premier. delta est null pour une sonde seule.
 */
function get_weather_rooms(array $live_devices) {
    $sensors = []; // [pièce, libellé, mesures]
    $weather_time = @filemtime(dirname(__DIR__) . '/data/weather.json');
    foreach (read_data('weather.json') as $mod) {
        $name = $mod['name'] ?? '';
        if ($name === 'Regenwasser') continue;
        $outdoor = $name === 'Aussen';
        $sensors[] = [$outdoor ? 'Aussen' : get_sensor_room($name), $outdoor ? 'Station' : 'Netatmo', [
            'temp' => $mod['temp'] ?? null, 'hum' => $mod['hum'] ?? '--', 'co2' => $mod['co2'] ?? null,
            'battery' => $name === 'Station (Innen)' ? null : (array_key_exists('battery', $mod) ? $mod['battery'] : 100), // null : secteur
            'stale' => format_age($mod['time'] ?? $weather_time)
        ]];
    }
    $bath = $live_devices['192.168.0.67'] ?? [];
    if (isset($bath['temperature'])) {
        $sensors[] = [get_sensor_room('Badezimmer'), 'Tasmota', ['temp' => $bath['temperature'], 'hum' => $bath['humidity'] ?? '--', 'co2' => null, 'battery' => null, 'stale' => null]];
    }
    // Plusieurs sondes dans la même pièce
    $probes = ['bureau top' => ['Bureau', 'Haut'], 'bureau mid' => ['Bureau', 'Milieu'], 'bureau bas' => ['Bureau', 'Bas']];
    foreach ($live_devices as $device) {
        if (stripos($device['mqtt_name'] ?? '', 'govee_') !== 0) continue;
        $room = get_sensor_room(ucfirst(str_replace('_', ' ', substr($device['mqtt_name'], 6))));
        [$room, $label] = $probes[strtolower(trim($room))] ?? [$room, $room];
        $sensors[] = [$room, $label, [
            'temp' => $device['temperature'] ?? null, 'hum' => $device['humidity'] ?? '--', 'co2' => null,
            'battery' => isset($device['battery']) ? (int)$device['battery'] : null, 'stale' => null
        ]];
    }

    $groups = [];
    foreach ($sensors as [$room, $label, $sensor]) $groups[$room][] = ['label' => $label] + $sensor;
    if (isset($groups['Aussen'])) $groups = ['Aussen' => $groups['Aussen']] + $groups;

    $order = ['Netatmo' => 1, 'Haut' => 2, 'Milieu' => 3, 'Bas' => 4];
    foreach ($groups as $room => $list) {
        usort($list, fn($a, $b) => ($order[$a['label']] ?? 99) <=> ($order[$b['label']] ?? 99));
        // Une mesure ancienne ne fausse pas la moyenne (sauf si c'est la seule sonde)
        $temps = array_column(array_filter($list, fn($s) => is_numeric($s['temp']) && (count($list) === 1 || !$s['stale'])), 'temp');
        $groups[$room] = [
            'outdoor' => $room === 'Aussen',
            'temp'    => $temps ? array_sum($temps) / count($temps) : null,
            'delta'   => count($list) === 1 ? null : ($temps ? max($temps) - min($temps) : null),
            'sensors' => $list
        ];
    }
    return $groups;
}

/** Étiquettes d'une pièce qui n'a qu'une sonde */
function render_sensor_chips(array $group) {
    $s = $group['sensors'][0];
    $low = $s['battery'] !== null && $s['battery'] <= 20;
    return ($s['stale'] ? '<span class="chip chip-warn">⚠️ il y a ' . $s['stale'] . '</span>' : '')
        . ($s['battery'] !== null
            ? '<span class="chip' . ($low ? ' chip-warn' : '') . '" title="Batterie"><i>' . ($low ? '🪫' : '🔋') . '</i> ' . $s['battery'] . ' %</span>'
            : '<span class="chip" title="Alimenté par câble / Secteur"><i>⚡</i> Secteur</span>')
        . '<span class="chip"><i>💧</i> Humidité ' . $s['hum'] . ' %</span>'
        . ($s['co2'] ? '<span class="chip' . ($s['co2'] > 1000 ? ' chip-warn' : '') . '">CO2 ' . $s['co2'] . ' ppm</span>' : '')
        . ($group['outdoor'] ? '<span class="chip"><i>📍</i> Sangenstedt</span>' : '');
}

/** Détail d'une pièce à plusieurs sondes */
function render_probe_list(array $group) {
    $html = '<ul class="probe-list">';
    foreach ($group['sensors'] as $s) {
        $low = $s['battery'] !== null && $s['battery'] <= 20;
        $html .= '<li class="probe-row"><span class="probe-name">' . esc($s['label']) . ($s['stale'] ? ' <small class="probe-alert">⚠️ il y a ' . $s['stale'] . '</small>' : '') . '</span>'
            . ($s['co2'] ? '<span' . ($s['co2'] > 1000 ? ' class="probe-alert"' : '') . '>CO2 ' . $s['co2'] . '</span>' : '')
            . '<span><i>💧</i>' . $s['hum'] . ' %</span>'
            . ($s['battery'] !== null ? '<span' . ($low ? ' class="probe-alert"' : '') . '><i>' . ($low ? '🪫' : '🔋') . '</i>' . $s['battery'] . ' %</span>' : '')
            . '<span class="probe-temp">' . (is_numeric($s['temp']) ? format_temp($s['temp']) . '°' : '--') . '</span></li>';
    }
    return $html . '</ul>';
}

// --- Électricité (strom.php) ---

/** Puissances par pièce et totaux de la maison ; $sys : section [System] */
function get_power_data(array $rooms, array $live_devices) {
    $sys = $rooms['System'] ?? [];
    $defaults = $rooms['Defaults'] ?? [];
    $read = function($ip, $relay) use ($live_devices) {
        $d = $live_devices[$ip] ?? null;
        if (!is_recent($d)) return null;
        return isset($d['channel_states'], $d['channels'][$relay]) ? $d['channels'][$relay] : ($d['power'] ?? 0.0);
    };

    // Appareils branchés derrière un autre compteur : texte cherché dans le label => puissance à en déduire
    $behind = ['pc famille' => 0, 'écrans raf' => 0, 'lumière commode' => 0, 'lumière sdb' => 0, 'moniteur bureau' => 0];
    $meters = [];
    foreach ($rooms as $name => $data) {
        if ($name === 'System' || $name === 'Defaults') continue;
        foreach ((array)($data['devices'] ?? []) as $dev) {
            $parts = explode('|', $dev);
            if (count($parts) < 4) continue;
            [$type, $ip, $relay, $label] = $parts;
            $power = $read($ip, $relay);
            $text = mb_strtolower($label);
            foreach ($behind as $search => $_) {
                if (strpos($text, $search) !== false || ($search === 'moniteur bureau' && $ip === '192.168.0.64')) $behind[$search] = $power ?? 0;
            }
            if ($type === 'socket' || $type === 'light_p') {
                $meters[$name][] = ['label' => $label, 'text' => $text, 'ip' => $ip, 'power' => $power, 'icon' => $parts[4] ?? ($defaults[$type] ?? '🔌')];
            }
        }
    }
    $deduct = ['armoire réseau' => 'pc famille', 'pc raf' => 'écrans raf', 'réseau rez-de-chaussée' => 'lumière commode', 'salle de bain' => 'lumière sdb', 'pc bureau' => 'moniteur bureau'];

    // Cycle en cours ou terminé de la machine à laver et du lave-vaisselle
    $badges = [];
    foreach (['192.168.0.54' => 'sha_monitor_state_wm.json', '192.168.0.49' => 'sha_monitor_state_gs.json'] as $ip => $file) {
        $monitor = read_data($file);
        $left = $monitor['time_left_display'] ?? 0;
        if (($monitor['state'] ?? '') === 'RUNNING') {
            $badges[$ip] = '<span class="badge badge-ember">🔄 En cours</span>';
        } elseif (($monitor['state'] ?? '') === 'FINISHED' && $left > 0) {
            $badges[$ip] = '<span class="badge badge-ember badge-good">✨ Terminé (' . sprintf('%02dm', ceil($left / 60)) . ')</span>';
        }
    }

    $result = [];
    $sum = 0;
    foreach ($meters as $name => $list) {
        $total = 0;
        foreach ($list as &$m) {
            $m['offline'] = $m['power'] === null;
            $m['badge'] = $badges[$m['ip']] ?? '';
            if ($m['offline']) continue;
            foreach ($deduct as $search => $other) {
                if (strpos($m['text'], $search) !== false) $m['power'] = max(0, $m['power'] - $behind[$other]);
            }
            $total += $m['power'];
        }
        unset($m);
        $sum += $total;
        $result[$name] = ['icon' => $rooms[$name]['icon'] ?? '🏠', 'wide' => !empty($rooms[$name]['wide_display']), 'total' => $total, 'devices' => $list];
    }

    $meter = fn($key) => $live_devices[$sys[$key] ?? '']['power'] ?? null;
    $house = $meter('ip_verteiler_haus') ?? 0; // négatif quand le surplus solaire part vers le réseau
    $solar = $meter('ip_solar_tasmota') ?? 0;
    $used = max(0, $house + $solar);
    return [
        'rooms'    => $result,
        'house'    => $house,
        'solar'    => $solar,
        'annex'    => $meter('ip_verteiler_bbh') ?? 0,
        'used'     => $used,
        'coverage' => $used > 0 ? min(round($sum / $used * 100), 100) : 0,
        // Sans compteur principal, l'autonomie est inconnue (0 W passerait pour 100 %)
        'autonomy' => $meter('ip_verteiler_haus') === null ? null : ($house > 0 ? min(round($solar / $used * 100), 100) : ($solar > 0 ? 100 : 0))
    ];
}

/** Ligne d'un appareil mesuré ; .powered : il consomme, son icône et sa valeur s'allument */
function render_power_row(array $m) {
    return '<li class="device' . ($m['offline'] ? ' offline' : (round($m['power']) > 0 ? ' powered' : '')) . '"><span class="device-icon" aria-hidden="true">' . $m['icon'] . '</span><span class="device-name">' . esc($m['label']) . '</span>' . $m['badge']
        . ($m['offline'] ? '<span class="offline-tag">Hors ligne</span>' : '')
        . '<span class="device-power">' . ($m['offline'] ? '—' : round($m['power'])) . ' <small>W</small></span></li>';
}

/** Pastille « ⚡ 86 W » d'une pièce */
function render_power_badge($watts) {
    return '<span class="badge badge-ember' . (round($watts) > 0 ? '' : ' badge-none') . '">⚡ ' . round($watts) . ' W</span>';
}

/** Consommation totale, avec les jauges de couverture et d'autonomie */
function render_power_total(array $p) {
    $gauge = fn($class, $title, $value) => '<div class="gauge' . $class . '"><div class="gauge-head"><span>' . $title . '</span><b>' . ($value ?? '--') . ' %</b></div><div class="gauge-bar"><div style="width: ' . ($value ?? 0) . '%;"></div></div></div>';
    return '<div class="power-body"><div class="reading">' . round($p['used']) . '<span>W</span></div><div class="gauges">'
        . $gauge('', 'Couverture (somme des pièces)', $p['coverage']) . $gauge(' gauge-solar', 'Autonomie (solaire)', $p['autonomy']) . '</div></div>';
}

/** Les trois compteurs : tableau maison, solaire, tableau cabanon ; $card : chacun dans sa carte */
function render_power_counters(array $p, $card = '') {
    $export = $p['house'] < 0;
    $counter = fn($class, $title, $watts) => "<div class=\"{$card}counter$class\"><span>$title</span><b>" . round($watts) . ' <small>W</small></b></div>';
    return $counter($export ? ' counter-good' : '', 'Tableau maison' . ($export ? ' · Injection' : ''), $p['house'])
        . $counter(' counter-solar', 'Solaire', $p['solar']) . $counter('', 'Tableau cabanon', $p['annex']);
}

// --- Chauffage et climatisation (heiz.php) ---

/** Modes des climatisations Daikin */
const KLIMA_MODES = ['heating' => 'Chauffage', 'cooling' => 'Clim', 'auto' => 'Auto', 'dry' => 'Déshum.', 'fanOnly' => 'Ventil.'];

/** État du Cube 2, des thermostats et contacts, des climatisations, et températures Netatmo par pièce */
function get_climate_state() {
    $cul = get_maxcube_live_data(dirname(__DIR__) . '/data/heiz_cul_out.json');
    $temps = [];
    foreach (read_data('weather.json') as $sensor) {
        if (isset($sensor['name'], $sensor['temp'])) $temps[mb_strtolower(get_sensor_room(trim($sensor['name'])))] = round((float)$sensor['temp'], 1);
    }
    return ['cube' => $cul['system'], 'cube_ok' => ($cul['system']['cul_status'] ?? '') === 'CONNECTED', 'devices' => $cul['devices'], 'daikin' => read_data('daikin.json'), 'temps' => $temps];
}

/** Relevé toutes les 15 min (quota de l'API Daikin) : hors ligne après 2 relevés manqués */
function is_klima_online(array $unit) {
    return !empty($unit['online']) && abs(time() - ($unit['last_seen'] ?? 0)) < 2400;
}

/** Un thermostat ou un contact muet depuis plus d'un jour : son dernier état ne dit plus rien */
function get_radio_silence($live) {
    if (empty($live['last_seen'])) return 'Aucun message reçu';
    return time() - $live['last_seen'] > 86400 ? 'Muet depuis ' . format_age($live['last_seen']) : null;
}

/** État de la liaison radio des thermostats */
function render_cube_status(array $climate) {
    $cube = $climate['cube'];
    $ok = $climate['cube_ok'];
    return '<div class="cube-body"><span class="chip' . ($ok ? '' : ' chip-warn') . '">' . ($ok ? 'Connecté' : 'Injoignable') . '</span>'
        . '<span class="chip">Quota radio : ' . ($ok ? (int)$cube['duty_val'] . ' %' : '--') . '</span>'
        . '<span class="chip" title="' . esc($cube['firmware']) . '">Modem : ' . esc(preg_match('/V [\d.]+ [\w-]+/', $cube['firmware'], $m) ? $m[0] : $cube['firmware']) . '</span>'
        . ($ok && !empty($cube['updated_at']) ? '<span class="chip">Mis à jour le ' . date('d/m à H:i', $cube['updated_at']) . '</span>' : '') . '</div>'
        . ($ok ? '' : '<div class="entry-alert cube-alert">⚠️ Les thermostats et les fenêtres ne sont plus suivis, leur dernier état connu est affiché. Les ordres de chauffage sont bloqués jusqu\'au retour du Cube.</div>');
}

/** Choix de la consigne, par demi-degré */
function render_setpoint_select($current, $min, $max, $disabled, $label) {
    $html = '<select class="field setpoint" aria-label="Consigne ' . esc($label) . '"' . ($disabled ? ' disabled' : '') . '>';
    if ($current === null) $html .= '<option>--</option>';
    for ($t = $min; $t <= $max; $t += 0.5) {
        $value = number_format($t, 1, '.', '');
        $html .= "<option value=\"$value\"" . ($current !== null && abs($t - $current) < 0.1 ? ' selected' : '') . ">$value °C</option>";
    }
    return $html . '</select>';
}

/**
 * Affiche les thermostats, climatisations et fenêtres d'une pièce de get_climate_rooms().
 * Chaque partie a sa rangée dans heiz.php, commune aux cartes voisines. $klima_power : puissance mesurée de la climatisation, en W.
 */
function render_climate_parts($name, array $room, array $climate, $klima_power = null) {
    $valve_modes = ['AUTO' => 'Auto', 'MANUAL' => 'Manuel', 'VACATION' => 'Vacances', 'BOOST' => 'Boost'];
    $degrees = fn($value) => is_numeric($value) ? number_format($value, 1) . '<span>°</span>' : '--';
?>
    <?php if ($room['valves']): ?>
    <div class="climate-valves">
        <?php foreach ($room['valves'] as $rf => $valve):
            $live = $climate['devices'][$rf] ?? null;
            $silent = get_radio_silence($live);
            $window_open = !empty($live['win']);
            $boost = !empty($live['boost']);
            $locked = !$climate['cube_ok'] || $window_open || $boost;
            $soll = $live ? (float)($live['soll'] ?? 20) : null;
            $status = match (true) {
                $live === null        => 'En attente',
                !empty($live['err'])  => 'Erreur',
                $window_open          => 'Fenêtre ouverte',
                $boost                => 'Boost',
                default               => $valve_modes[$live['mode'] ?? 'AUTO'] ?? $live['mode']
            };
            $heating = $live && !$silent && (int)($live['valve_pos'] ?? 0) > 0;
        ?>
        <div class="device climate-row<?= $heating ? ' on' : '' ?>">
            <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($valve['icon']) ?></span>
            <span class="device-name"><?= htmlspecialchars($valve['label']) ?><?php if ($silent): ?><small><?= $silent ?></small><?php endif; ?></span>
            <?php if (!empty($live['batt'])): ?><span class="chip chip-warn" role="img" aria-label="Pile faible" title="Pile faible">🪫</span><?php endif; ?>
            <span class="chip<?= $live === null || !empty($live['err']) || $window_open || $boost ? ' chip-warn' : '' ?>"><?= htmlspecialchars($status) ?></span>
        </div>
        <div class="climate-panel">
            <?php $old = $silent ? 'climate-old' : ''; // la mesure vient de Netatmo, pas du thermostat ?>
            <div class="climate-values">
                <div><small>Mesure</small><b><?= $degrees($climate['temps'][mb_strtolower($name)] ?? null) ?></b></div>
                <div class="<?= $old ?>"><small>Ouverture</small><b><?= empty($live['last_seen']) ? '--' : htmlspecialchars($live['valve_pos'] ?? '--') ?></b></div>
                <div class="climate-target <?= $old ?>"><small>Consigne</small><b><?= $degrees($soll) ?></b></div>
            </div>
            <div class="climate-controls">
                <?= render_setpoint_select($soll ?? 20.0, 5, 30, $locked, $valve['label'] . ' ' . $name) ?>
                <button type="button" class="device-btn" onclick="setRoomTemperature('<?= $rf ?>', this)"<?= $locked ? ' disabled' : '' ?>>OK</button>
                <button type="button" class="device-btn" onclick="triggerRoomBoost('<?= $rf ?>', this)"<?= $locked ? ' disabled' : '' ?>><?= $boost ? 'Boost actif' : 'Boost' ?></button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($room['klimas']): ?>
    <div class="climate-klimas">
        <?php foreach ($room['klimas'] as $klima):
            $id = $klima['id'];
            $unit = $climate['daikin'][$id] ?? [];
            $online = is_klima_online($unit);
            $state = strtoupper($unit['state'] ?? 'OFF');
            $mode = $unit['mode'] ?? '';
            $soll = isset($unit['soll']) ? (float)$unit['soll'] : null; // pas de consigne en déshumidification / ventilation
            $error = $unit['error'] ?? (!empty($unit['fault']) ? "Défaut signalé par l'unité" : null);
            $label = htmlspecialchars($klima['label'], ENT_QUOTES);
        ?>
        <div class="device climate-row<?= $online ? ($state === 'ON' ? ' on' : '') : ' offline' ?>">
            <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($klima['icon']) ?></span>
            <span class="device-name"><?= $label ?></span><?php if ($klima_power !== null): ?><span class="device-power"><?= round($klima_power) ?> <small>W</small></span><?php endif; ?>
            <?php if (!$online): ?><span class="offline-tag">Hors ligne</span><?php endif; ?>
            <button type="button" class="switch" role="switch" aria-checked="<?= $state === 'ON' ? 'true' : 'false' ?>" aria-label="<?= $label ?> <?= htmlspecialchars($name, ENT_QUOTES) ?>" data-type="klima" data-ip="<?= $id ?>" data-relay="<?= htmlspecialchars($klima['relay'], ENT_QUOTES) ?>" data-state="<?= htmlspecialchars($state) ?>" data-label="<?= $label ?>"<?= $online ? '' : ' disabled' ?>></button>
        </div>
        <div class="climate-panel">
            <?php if ($online && $error): ?><div class="entry-alert">⚠️ <?= htmlspecialchars($error) ?></div><?php endif; ?>
            <div class="climate-values<?= $online ? '' : ' climate-old' ?>">
                <div><small>Pièce</small><b><?= $degrees($unit['room_temp'] ?? null) ?></b></div>
                <div class="climate-target"><small>Consigne</small><b><?= $degrees($soll) ?></b></div>
            </div>
            <div class="climate-controls">
                <select class="field" aria-label="Mode <?= $label ?> <?= htmlspecialchars($name, ENT_QUOTES) ?>" onchange="setKlimaMode('klima_<?= $id ?>', this)"<?= $online ? '' : ' disabled' ?>>
                    <?php foreach ($unit['modes'] ?? [] as $m): ?>
                    <option value="<?= htmlspecialchars($m) ?>"<?= $m === $mode ? ' selected' : '' ?>><?= htmlspecialchars(KLIMA_MODES[$m] ?? $m) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= render_setpoint_select($soll, (float)($unit['min'] ?? 16), (float)($unit['max'] ?? 30), !$online || $soll === null, $klima['label'] . ' ' . $name) ?>
                <button type="button" class="device-btn" onclick="setRoomTemperature('klima_<?= $id ?>', this)"<?= $online && $soll !== null ? '' : ' disabled' ?>>OK</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($room['windows']): ?>
    <div class="climate-windows">
        <?php foreach ($room['windows'] as $rf => $window):
            $live = $climate['devices'][$rf] ?? null;
            $silent = get_radio_silence($live);
        ?>
        <div class="device climate-row">
            <span class="device-icon" aria-hidden="true"><?= htmlspecialchars($window['icon']) ?></span>
            <span class="device-name"><?= htmlspecialchars($window['label']) ?><?php if ($silent): ?><small><?= $silent ?></small><?php endif; ?></span>
            <?php if (!empty($live['batt'])): ?><span class="chip chip-warn" role="img" aria-label="Pile faible" title="Pile faible">🪫</span><?php endif; ?>
            <span class="chip<?= !empty($live['is_open']) ? ' chip-warn' : '' ?>"><?= empty($live['last_seen']) ? '--' : (!empty($live['is_open']) ? 'Ouvert' : 'Fermé') ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
<?php
}

/** Objectifs du jour : choisis une fois par jour, puis gardés ; faits si la tâche a été validée aujourd'hui */
function get_daily_goals(array $tasks_by_room) {
    $daily = read_data('daily_tasks_cache.json');
    $picked = ($daily['date'] ?? '') === date('Y-m-d') ? ($daily['tasks'] ?? []) : [];
    if (!$picked && ($picked = pick_daily_tasks($tasks_by_room))) {
        file_put_contents(dirname(__DIR__) . '/data/daily_tasks_cache.json', json_encode(['date' => date('Y-m-d'), 'tasks' => $picked], JSON_PRETTY_PRINT));
    }
    $goals = [];
    foreach ($picked as $goal) {
        $t = $tasks_by_room[$goal['room']][$goal['id']] ?? null; // une tâche supprimée disparaît
        if ($t !== null) $goals[] = ['label' => $t['label'], 'room' => $goal['room'], 'done' => $t['last_done'] >= strtotime('today')];
    }
    return $goals;
}

/**
 * Propreté d'un ensemble de tâches : moyenne pondérée par leur effort, 100 s'il n'y en a aucune.
 * Une tâche très en retard compte au pire pour -100 %.
 */
function get_cleanliness(array $tasks) {
    $sum = $effort = 0;
    foreach ($tasks as $t) {
        $weight = max(1, min(5, (int)($t['effort'] ?? 1)));
        $sum += max(-100, get_task_score($t)) * $weight;
        $effort += $weight;
    }
    return $effort > 0 ? round($sum / $effort) : 100;
}

/** Routeurs déclarés dans [System] ; le premier est le principal (DHCP) */
function get_router_ips(array $rooms) {
    $ips = [];
    foreach ($rooms['System'] ?? [] as $key => $value) {
        if (strpos($key, 'ip_routeur_') === 0 && filter_var($value, FILTER_VALIDATE_IP)) $ips[] = $value;
    }
    return $ips;
}

/** Appareils du réseau par statut, sans les routeurs ; acked : absents acquittés, sortis des autres groupes */
function group_network_devices(array $devices, array $router_ips) {
    $acks = get_network_acks($devices);
    $groups = ['offline' => [], 'online' => [], 'unknown' => [], 'acked' => []];
    foreach ($devices as $d) {
        if (array_intersect($d['ips'], $router_ips)) continue;
        $d['acked'] = $acks[network_ack_key($d)] ?? null;
        $groups[$d['acked'] ? 'acked' : $d['status']][] = $d;
    }
    return $groups;
}

// --- Accueil seulement ---

/** Niveau de crue relevé par Zabbix : [classe CSS, texte, date, retard s'il a plus de 24 h] */
function get_flood_level($flood) {
    if (!$flood || empty($flood['time'])) return ['crue-inconnu', '--', null, null];
    $value = mb_strtolower(trim($flood['value']));
    // Classes de la station : sehr niedrig, niedrig, normal, hoch, sehr hoch… Un mot inconnu est affiché tel quel, en gris
    [$class, $text] = match (true) {
        str_contains($value, 'niedrig')             => ['crue-bas', 'Bas'],
        $value === 'normal'                         => ['crue-normal', 'Normal'],
        $value === 'hoch'                           => ['crue-haut', 'Haut'],
        str_contains($value, 'hoch')                => ['crue-tres-haut', 'Très haut'],
        default                                     => ['crue-inconnu', $value === '' ? '--' : $flood['value']]
    };
    $late = time() - $flood['time'] > 86400 ? format_age($flood['time']) : null;
    return [$class . ($late ? ' crue-perimee' : ''), $text, date('d/m/Y \à H:i', $flood['time']), $late];
}

/** Jour en toutes lettres : « Aujourd'hui », « Hier », « Demain », « Dimanche 3 janvier » */
function format_day($time) {
    $near = [date('Ymd', strtotime('yesterday')) => 'Hier', date('Ymd') => "Aujourd'hui", date('Ymd', strtotime('tomorrow')) => 'Demain'];
    if (isset($near[date('Ymd', $time)])) return $near[date('Ymd', $time)];
    $days = ['Dimanche', 'Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi'];
    $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    $number = (int)date('j', $time);
    return $days[date('w', $time)] . ' ' . ($number === 1 ? '1er' : $number) . ' ' . $months[date('n', $time) - 1];
}

/** Date d'un événement : « Aujourd'hui à 18:30 », « Demain », « Dimanche 3 janvier », ou sa fin s'il a déjà commencé */
function format_event_date(array $event) {
    // Une journée entière finit à minuit le lendemain
    $last = $event['all_day'] ? $event['end'] - 1 : $event['end'];
    if ($event['all_day']) {
        if ($event['start'] > time() || date('Ymd', $event['start']) === date('Ymd', $last)) return format_day($event['start']);
        return date('Ymd', $last) === date('Ymd') ? "Jusqu'à ce soir" : "Jusqu'au " . lcfirst(format_day($last));
    }
    if ($event['start'] > time()) return format_day($event['start']) . ' à ' . date('H:i', $event['start']);
    return "En cours, jusqu'" . (date('Ymd', $last) === date('Ymd') ? 'à ' . date('H:i', $last) : 'au ' . lcfirst(format_day($last)) . ' à ' . date('H:i', $last));
}

/** Notifications envoyées par sha_push.py, la dernière en premier, par jour : « Aujourd'hui » => [notification, …] */
function get_notifications() {
    $days = [];
    foreach (array_reverse(read_data('notifications.json')) as $n) $days[format_day($n['time'])][] = $n;
    return $days;
}

/** Nom d'un appareil du journal, ou son numéro et son service push s'il n'en a pas */
function get_push_device_name(array $device) {
    if (!empty($device['name'])) return $device['name'];
    $services = ['apple.com' => 'Apple', 'mozilla.com' => 'Firefox', 'googleapis.com' => 'Google', 'windows.com' => 'Microsoft'];
    foreach ($services as $domain => $label) {
        if (str_ends_with($device['service'], $domain)) return "Appareil {$device['number']} ($label)";
    }
    return "Appareil {$device['number']}";
}

/** Prochains événements des agendas lus par agenda_fetch.py : [connecté, [[icône, titre, date], …], [avertissement, …]] */
function get_agenda($limit = 5) {
    $agenda = read_data('agenda.json');
    $icons = ['rendez-vous' => '📅', 'rappel' => '📌', 'anniversaire' => '🎂'];
    $events = $warnings = [];
    foreach ($agenda['calendars'] ?? [] as $name => $calendar) {
        if ($calendar['error'] && (!$calendar['updated'] || format_age($calendar['updated']))) $warnings[] = "$name : " . $calendar['error'];
        foreach ($calendar['events'] as $event) {
            // Un même événement peut être dans deux agendas
            if ($event['end'] > time() || $event['start'] > time()) $events[$event['start'] . mb_strtolower($event['title'])] ??= $event + ['icon' => $icons[$calendar['type']] ?? '📅'];
        }
    }
    $late = !empty($agenda['calendars']) ? format_age($agenda['updated']) : null;
    if ($late) $warnings = ["Pas à jour depuis $late"];
    usort($events, fn($a, $b) => $a['start'] <=> $b['start']);
    return [!empty($agenda['calendars']), array_map(fn($e) => [$e['icon'], $e['title'], format_event_date($e)], array_slice($events, 0, $limit)), $warnings];
}

/** Ce qui demande attention, le plus grave en premier : [[grave, texte, détail], …] */
function get_watch_list(array $climate_rooms, array $climate, array $weather_rooms, array $network, array $groups, array $info) {
    $list = [];
    if (!$climate['cube_ok']) $list[] = [true, 'Cube 2 injoignable', 'Thermostats et fenêtres ne sont plus suivis'];
    if ($network['zabbix']['error']) $list[] = [true, $network['zabbix']['error'], 'Les appareils hors ligne peuvent manquer'];
    // Le Cube (son nom dans Zabbix) est déjà signalé ci-dessus
    $offline = array_filter($groups['offline'], fn($d) => $climate['cube_ok'] || $d['name'] !== 'Cube');
    if ($offline) {
        $names = array_values(array_map(fn($d) => $d['name'] !== '' ? $d['name'] : ($d['ips'][0] ?? $d['mac']), $offline));
        $critical = array_filter($offline, fn($d) => !empty($d['zabbix']['critical']));
        $list[] = [(bool)$critical, 'Hors ligne : ' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? ' et ' . (count($names) - 3) . ' de plus' : ''), $critical ? 'Dont un appareil critique' : ''];
    }

    $open = $details = $batteries = [];
    foreach ($climate_rooms as $name => $room) {
        $is_open = false;
        foreach ($room['windows'] as $rf => $window) {
            $live = $climate['devices'][$rf] ?? null;
            if (!empty($live['batt'])) $batteries[] = $window['label'] . ' ' . $name;
            if (empty($live['is_open']) || get_radio_silence($live)) continue;
            if (str_contains(mb_strtolower($window['label']), 'fenêtre')) $is_open = true;
            else $list[] = [true, $window['label'] . ' ouvert', $name];
        }
        $heating = [];
        foreach ($room['valves'] as $rf => $valve) {
            $live = $climate['devices'][$rf] ?? null;
            if (!empty($live['batt'])) $batteries[] = $valve['label'] . ' ' . $name;
            if ((int)($live['valve_pos'] ?? 0) > 0 && !get_radio_silence($live)) $heating[] = 'chauffage ouvert à ' . (int)$live['valve_pos'] . ' %';
        }
        foreach ($room['klimas'] as $klima) {
            $unit = $climate['daikin'][$klima['id']] ?? [];
            if (is_klima_online($unit) && strtoupper($unit['state'] ?? '') === 'ON') $heating[] = 'clim en mode ' . (KLIMA_MODES[$unit['mode'] ?? ''] ?? ($unit['mode'] ?? '--'));
        }
        if ($is_open) {
            $open[] = $name;
            if ($heating) $details[] = $name . ' : ' . implode(', ', $heating);
        }
    }
    if ($open) $list[] = [true, (count($open) > 1 ? 'Fenêtres ouvertes : ' : 'Fenêtre ouverte : ') . implode(', ', $open), implode(' · ', $details)];

    $air = $old = [];
    foreach ($weather_rooms as $name => $group) {
        $place = $group['outdoor'] ? 'Station extérieure' : $name;
        foreach ($group['sensors'] as $s) {
            $sensor = $place . (count($group['sensors']) > 1 ? ' (' . $s['label'] . ')' : '');
            if ($s['stale']) $old[] = $sensor;
            elseif ($s['co2'] > 1000) $air[$place] = $place . ' ' . $s['co2'] . ' ppm';
            if ($s['battery'] !== null && $s['battery'] <= 30) $batteries[] = $sensor . ' ' . $s['battery'] . ' %';
        }
    }
    if ($air) $list[] = [true, 'À aérer : ' . implode(', ', array_keys($air)), 'CO2 : ' . implode(', ', $air)];

    $exploits = array_filter(array_merge([], ...array_column($info['groups'] ?? [], 'items')), fn($i) => $i['level'] === 'danger');
    if ($exploits) {
        $attacked = array_column(array_filter($exploits, fn($i) => $i['attacked']), 'name');
        $list[] = [true, count($exploits) . ' logiciel' . (count($exploits) > 1 ? 's' : '') . ' avec exploit connu', $attacked ? 'Dont ' . implode(', ', $attacked) . ', déjà visé par de vraies attaques' : ''];
    }
    if ($old) $list[] = [false, 'Sans mesure récente', implode(', ', $old)];
    if ($batteries) $list[] = [false, count($batteries) . ' pile' . (count($batteries) > 1 ? 's' : '') . ' faible' . (count($batteries) > 1 ? 's' : ''), implode(', ', $batteries)];

    usort($list, fn($a, $b) => $b[0] <=> $a[0]);
    return $list;
}
