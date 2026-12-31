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
            'next_fmt'   => 'MAJ...',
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

    // Calcul du rafraîchissement restant basé sur l'âge réel du fichier JSON (cycle de 5 min)
    $file_time = filemtime($json_path);
    $next_up = ($file_time + 300) - time();
    $data['system']['next_fmt'] = ($next_up > 0) ? sprintf("%02dm %02ds", floor($next_up / 60), $next_up % 60) : "MAJ...";

    return $data;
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
            $days = (time() - $t['last_done']) / 86400;
            $flat[] = [
                'room' => $room,
                'id' => $id,
                'label' => $t['label'],
                'effort' => (int)$t['effort'],
                'score' => round(100 * (1 - $days / max(1, (float)($t['freq'] ?? 1)))),
                'days_elapsed' => $days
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

/** Couleur d'un score de propreté */
function get_task_status_color($score) {
    if ($score <= 0) return 'var(--red)';
    if ($score <= 25) return 'var(--orange)';
    if ($score <= 50) return 'var(--yellow)';
    return 'var(--green)';
}

/** Âge lisible d'une mesure devenue trop ancienne, ou null si elle est récente (< 1 h) */
function format_age($timestamp) {
    $age = time() - (int)$timestamp;
    if ($age < 3600) return null;
    return $age < 86400 ? floor($age / 3600) . ' h' : floor($age / 86400) . ' j';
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
