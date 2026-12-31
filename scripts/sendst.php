<?php
ini_set('display_errors', 0);
error_reporting(0);

$ip = $_SERVER["REMOTE_ADDR"] ?? '';
$ipexpl = explode(".", $ip);

$master = $_GET['master'] ?? '';
$slave = $_GET['slave'] ?? '';
$state = $_GET['state'] ?? '';
$ajax = isset($_GET['ajax']);

// 🟩 SÉCURITÉ : Whitelist stricte sur l'état pour bloquer toute injection Shell
// Un état absent ou invalide est refusé : "off" ouvre les volets, ce n'est pas une valeur par défaut sûre
$state = is_string($state) ? strtolower($state) : '';
$state_ok = in_array($state, ['on', 'off'], true);

/** Envoie un ordre radio ; renvoie false si le script échoue ou si la passerelle ne répond pas */
function send_shutter($master, $slave, $state) {
    exec(escapeshellarg(__DIR__ . '/senditgw433.py') . ' ' . escapeshellarg($master) . ' ' . escapeshellarg($slave) . ' ' . $state . ' 2>&1', $output, $code);
    if ($code !== 0) {
        error_log("sendst.php: $master $slave $state -> " . (end($output) ?: "code $code"));
    }
    return $code === 0;
}

$error = null;
if (!$state_ok) {
    $error = 'Ungültiger Befehl';
} elseif ($ipexpl[0] == 172 && $ipexpl[1] == 18) {
    if ($master === "all") {
        // Volet => pause avant l'envoi (secondes), pour ne pas mélanger les trames radio
        $shutters = ['2' => 0, '3' => 1, '4' => 2, '5' => 2];
        // Exclusion du canal D 1 lors d'une commande globale "off"
        if ($state !== 'off') {
            $shutters['1'] = 2;
        }
    } else {
        $shutters = [$slave => 0];
    }

    foreach ($shutters as $id => $pause) {
        sleep($pause);
        if (!send_shutter($master === "all" ? 'D' : $master, (string)$id, $state)) {
            $error = '433-MHz-Gateway antwortet nicht';
        }
    }
} else {
    $error = 'Zugriff verweigert';
}

if ($ajax) {
    header('Content-Type: application/json');
    echo json_encode($error === null ? ["status" => "success"] : ["status" => "error", "message" => $error]);
    exit;
}

$return = $_GET['return'] ?? 'index';
// 🟩 SÉCURITÉ : Sanitization de l'en-tête de redirection
$clean_return = preg_replace('/[^a-zA-Z0-9_-]/', '', $return);
header("Location: {$clean_return}.php");
exit;