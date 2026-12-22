<?php
// api/shell_lib.php — decisões puras do relay da Shell remota (sem BD; testadas em tests/shell/test_shell_lib.php).

const SH_HOLD_DEFAULT  = 20;    // s de long-poll quando o agente não pede (agentes ≤ 1.1)
const SH_HOLD_MAX      = 25;    // máximo que o agente pode pedir (fica abaixo dos timeouts habituais de proxies)
const SH_CLOSE_RESEND  = 15;    // s antes de um pedido de fecho já enviado voltar a acordar o long-poll
const SH_LOST_GRACE    = 10;    // s depois de abrir/actividade antes de dar uma sessão como perdida pelo agente
const SH_UPDATE_CHECK  = 120;   // s depois de oferecer uma actualização: se o agente continuar antigo, falhou
const SH_AUTO_RETRY    = 21600; // s (6 h) entre ofertas automáticas de actualização ao mesmo agente

// Script do agente (assets/shell/pk_shell_agent.py) personalizado: instalador (com código) ou actualização (código vazio).
// Usado por api/shell.php e pelo AI Image (receita remote-shell), para os dois instalarem exactamente o mesmo.
function sh_fill_script(string $tpl, string $apiUrl, string $pairCode, string $name, string $runAs = ''): string {
    return strtr($tpl, [
        '__PK_API_URL__'   => $apiUrl,
        '__PK_PAIR_CODE__' => $pairCode,
        '__PK_DEVICE__'    => preg_replace('/[^\w .\-]/u', '', $name),
        '__PK_RUN_AS__'    => $runAs,
    ]);
}

// Segundos que o pedido agent_poll fica à espera (0 = responde já, ex. --status).
function sh_poll_hold(array $in): int {
    if (!empty($in['nowait'])) return 0;
    $w = isset($in['wait']) ? (int)$in['wait'] : SH_HOLD_DEFAULT;
    return max(1, min(SH_HOLD_MAX, $w));
}

// Pausa entre consultas à BD durante o long-poll: curta com shells abertas (teclas), maior em repouso.
function sh_poll_tick_us(array $agentSessions): int {
    return $agentSessions ? 150000 : 500000;
}

// Os tempos («há quantos segundos») vêm calculados pelo MySQL (NOW()), para não depender do fuso do PHP.

// Um pedido de fecho só acorda o long-poll se for novo ou se já passou SH_CLOSE_RESEND desde o último envio.
// Sem isto, um agente que não consegue fechar uma sessão (≤ 1.1: PTY preso) recebia «close» em ciclo apertado.
// $rows: [['id'=>, 'sent_ago'=> null|segundos], …]
function sh_close_wakes(array $rows): bool {
    foreach ($rows as $r) {
        if ($r['sent_ago'] === null || (int)$r['sent_ago'] >= SH_CLOSE_RESEND) return true;
    }
    return false;
}

// Sessões 'open' que o agente já não tem (reiniciou, perdeu a resposta…) → devem ser fechadas.
// $open: [['id'=>, 'idle'=> segundos desde last_activity (null = nunca)], …]
function sh_lost_sessions(array $open, array $agentSessions): array {
    $have = array_flip(array_map('intval', $agentSessions));
    $lost = [];
    foreach ($open as $s) {
        $id = (int)$s['id'];
        if (isset($have[$id])) continue;
        if ($s['idle'] === null || (int)$s['idle'] >= SH_LOST_GRACE) $lost[] = $id;
    }
    return $lost;
}

// Input só para sessões que o agente tem (ou que vão ser abertas nesta resposta): input para sessões que o
// agente não conhece nunca era confirmado e fazia o long-poll voltar logo, em ciclo.
function sh_input_sessions(array $agentSessions, array $opening): array {
    $ids = array_values(array_unique(array_map('intval', array_merge($agentSessions, $opening))));
    return array_values(array_filter($ids, fn($i) => $i > 0));
}

// Actualização do agente: ['offer' => bool, 'auto' => bool, 'fail' => ?string].
// $dev: agent_version, update_requested, offered_ago (s desde update_offered_at; null = nunca). Só sem shells abertas.
function sh_update_decision(array $dev, bool $hasSessions, string $latest, bool $autoEnabled): array {
    $no = ['offer' => false, 'auto' => false, 'fail' => null];
    if ($hasSessions || $latest === '' || $latest === '0') return $no;
    $ver = (string)($dev['agent_version'] ?? '');
    $old = $ver !== '' && version_compare($ver, $latest, '<');
    $ago = isset($dev['offered_ago']) && $dev['offered_ago'] !== null ? max(0, (int)$dev['offered_ago']) : null;
    $recent = $ago !== null && $ago < SH_UPDATE_CHECK;
    if (!empty($dev['update_requested'])) {
        // oferecida há pouco e o agente voltou sem a nova versão → não repetir em ciclo
        if ($recent) return ['offer' => false, 'auto' => false,
                             'fail' => 'o agente continua em v' . ($ver !== '' ? $ver : '?') . ' depois de oferecida a v' . $latest];
        return ['offer' => true, 'auto' => false, 'fail' => null];
    }
    if ($autoEnabled && $old && ($ago === null || $ago >= SH_AUTO_RETRY)) {
        return ['offer' => true, 'auto' => true, 'fail' => null];
    }
    return $no;
}

// Estatísticas enviadas pelo agente (≥ 1.2): só números/estado conhecidos, para mostrar no PK.
function sh_clean_stats($st): ?array {
    if (!is_array($st)) return null;
    $out = [];
    foreach (['requests', 'connects', 'dns', 'errors', 'uptime', 'polls', 'threads', 'req_per_h'] as $k) {
        if (isset($st[$k]) && is_numeric($st[$k])) $out[$k] = max(0, (int)$st[$k]);
    }
    if (isset($st['cpu_pct']) && is_numeric($st['cpu_pct'])) $out['cpu_pct'] = round(max(0, (float)$st['cpu_pct']), 2);
    if (isset($st['state']) && is_string($st['state'])) $out['state'] = mb_substr($st['state'], 0, 40);
    return $out ?: null;
}
