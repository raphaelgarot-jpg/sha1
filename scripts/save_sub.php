<?php

// 2. LOGIQUE MULTI-APPAREILS
$sub_file = dirname(__DIR__) . '/config/devices.json';
$raw_data = file_get_contents('php://input');
$new_sub = json_decode($raw_data, true);

if ($new_sub && isset($new_sub['endpoint'])) {
    $current_subs = [];

    // Charger l'existant
    if (file_exists($sub_file)) {
        $json_content = json_decode(file_get_contents($sub_file), true);
        
        // Gestion de la migration : si c'est un objet seul, on le met en tableau
        if (is_array($json_content)) {
            $current_subs = isset($json_content['endpoint']) ? [$json_content] : $json_content;
        }
    }

    // Nom choisi par l'utilisateur, affiché dans le journal des notifications
    $name = is_string($new_sub['name'] ?? null) ? mb_substr(trim($new_sub['name']), 0, 40) : '';
    unset($new_sub['name']);
    if ($name !== '') $new_sub['name'] = $name;

    // Vérifier si l'appareil (endpoint) est déjà dans la liste
    $exists = $renamed = false;
    foreach ($current_subs as $i => $s) {
        if ($s['endpoint'] === $new_sub['endpoint']) {
            $exists = true;
            if ($name !== '' && ($s['name'] ?? '') !== $name) {
                $current_subs[$i]['name'] = $name;
                $renamed = true;
            }
            break;
        }
    }

    // Ajouter si c'est un nouveau device
    if (!$exists || $renamed) {
        if (!$exists) $current_subs[] = $new_sub;
        if (file_put_contents($sub_file, json_encode($current_subs, JSON_PRETTY_PRINT), LOCK_EX)) {
            echo json_encode(["status" => "ok", "message" => $exists ? "Nom de l'appareil mis à jour." : "Nouvel appareil enregistré !"]);
        } else {
            echo json_encode(["status" => "error", "message" => "Impossible d'écrire dans devices.json"]);
        }
    } else {
        echo json_encode(["status" => "ok", "message" => "Appareil déjà connu."]);
    }
} else {
    echo json_encode(["status" => "error", "message" => "Données invalides"]);
}
