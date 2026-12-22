<?php
// api/aiimage_shell.php — instalar a Shell remota pelo Installation Manager (receita remote-shell, operação pk_shell_agent).
//
// O agente do AI Image não executa comandos: recebe o instalador da Shell remota (assets/shell/pk_shell_agent.py) já com um
// código de emparelhamento de uso único, num texto assinado pelo PK e ligado a UMA instalação. Só é enviado se um administrador
// aprovou essa instalação. O computador (shell_devices) fica do dono do servidor, privado salvo o parâmetro `shared`; a partir
// daí permissões, sessões e histórico são os de api/shell.php.

require_once __DIR__ . '/shell_lib.php';

const AI_SHELL_OP         = 'pk_shell_agent';
const AI_SHELL_PRODUCT    = 'pk-shell-agent';     // igual a SHELL_PRODUCT em pkagent_recipes.py
const AI_SHELL_TPL        = __DIR__ . '/../assets/shell/pk_shell_agent.py';
const AI_SHELL_PAIR_HOURS = 24;

function ai_shell_recipe(array $r): bool { return in_array(AI_SHELL_OP, (array)($r['operations'] ?? []), true); }

function ai_shell_device(PDO $pdo, $id): ?array {
    if (!$id) return null;
    $st = $pdo->prepare("SELECT * FROM shell_devices WHERE id=?");
    $st->execute([(int)$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Instalador para uma operação aprovada; null = não se envia (o agente recusa e diz porquê).
// $o: linha de aiimg_installs; $s: servidor; $apiUrl: URL de api/shell.php; $sign: fn(texto): assinatura; $isAdmin: fn(uid): bool
function ai_shell_offer(PDO $pdo, array $o, array $recipe, array $s, string $apiUrl, callable $sign, callable $isAdmin): ?array {
    if ($o['mode'] !== 'apply' || !ai_shell_recipe($recipe)) return null;
    if (empty($o['approved_by']) || !$isAdmin((int)$o['approved_by'])) return null;
    $dev = ai_shell_device($pdo, $o['shell_device_id'] ?? null);
    $now = date('Y-m-d H:i:s');
    if ($dev) {   // reenvio (a resposta anterior pode ter-se perdido): o mesmo código, se ainda não foi usado
        if (!$dev['pair_code'] || $dev['pair_expires'] <= $now) return null;
        $code = $dev['pair_code'];
    } else {
        $p = json_decode((string)$o['params_json'], true) ?: [];
        $code = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $pdo->prepare("INSERT INTO shell_devices (owner_id, name, notes, shared, pair_code, pair_expires) VALUES (?,?,?,?,?,?)")
            ->execute([$s['owner_id'], mb_substr((string)$s['name'], 0, 120), "Instalado pelo AI Image (operação #{$o['id']})", !empty($p['shared']) ? 1 : 0,
                       $code, date('Y-m-d H:i:s', time() + 3600 * AI_SHELL_PAIR_HOURS)]);
        $pdo->prepare("UPDATE aiimg_installs SET shell_device_id=? WHERE id=?")->execute([(int)$pdo->lastInsertId(), $o['id']]);
    }
    $man = json_encode(['product' => AI_SHELL_PRODUCT, 'install_id' => (int)$o['id'],
                        'script' => sh_fill_script((string)file_get_contents(AI_SHELL_TPL), $apiUrl, $code, (string)$s['name'])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($man === false) return null;
    return ['manifest' => $man, 'signature' => $sign($man)];
}

// Fim de uma operação: um código por usar não fica válido e uma instalação falhada ou desfeita não deixa acesso ao servidor.
function ai_shell_finish(PDO $pdo, array $o, bool $done): void {
    if ($o['mode'] === 'apply' && ($dev = ai_shell_device($pdo, $o['shell_device_id'] ?? null))) {
        if ($done && $dev['token_hash']) return;
        $pdo->prepare("DELETE FROM shell_devices WHERE id=?")->execute([$dev['id']]);
        $pdo->prepare("UPDATE aiimg_installs SET shell_device_id=NULL WHERE id=?")->execute([$o['id']]);
    } elseif ($o['mode'] === 'recover' && $done && !empty($o['recover_of'])) {
        $st = $pdo->prepare("SELECT shell_device_id FROM aiimg_installs WHERE id=? AND server_id=?");
        $st->execute([$o['recover_of'], $o['server_id']]);
        if ($dev = ai_shell_device($pdo, $st->fetchColumn())) $pdo->prepare("UPDATE shell_devices SET token_hash=NULL, pair_code=NULL WHERE id=?")->execute([$dev['id']]);
    }
}
