<?php
// api/shellmq_lib.php — funções puras do comando de instalação rápida do ShellMQ (testáveis sem MySQL).
require_once __DIR__ . '/broker_lib.php';

const SMQ_QUICK_HOST = 'vcriis01.inesctec.pt';   // broker onde os dispositivos se ligam
const SMQ_QUICK_USER = 'shelluser';              // utilizador MQTT; a password é a que está registada no PK
const SMQ_QUICK_HOURS = 1;                       // validade do comando (serve em vários dispositivos até expirar)
const SMQ_REPO_TGZ = 'https://github.com/fbnsantos/ShellMQ/archive/HEAD.tar.gz';   // sem releases: a última versão é o ramo principal

/** O servidor gerido em MQTT & WebRTC é este host? (hostname do agente, domínio do certificado ou nome) */
function smq_is_host(array $srv, string $host): bool {
    $m = bk_cfg($srv['mqtt_json'] ?? null, bk_mqtt_defaults());
    $h = strtolower($host);
    $names = array_merge([strtolower((string)($srv['hostname'] ?? '')), strtolower(trim((string)($srv['name'] ?? '')))], bk_acme_domains($m['acme_domains']));
    return $m['enabled'] && (in_array($h, $names, true) || in_array(explode('.', $h)[0], $names, true));
}
/** Host MQTT de uma ligação do ShellMQ (campo próprio ou o do URL) */
function smq_rec_host(array $b): string {
    return strtolower((string)($b['mqtt_host'] ?: (parse_url((string)$b['ws_url'], PHP_URL_HOST) ?: '')));
}
/**
 * Escolhe a password registada e a porta. $recs: ligações do ShellMQ que o utilizador pode usar;
 * $managed: servidores do tab Broker, com 'user_pass_enc' do utilizador MQTT (null se não existir/desactivado).
 * Devolve ['pass' => string|null, 'port' => int, 'tls' => bool, 'source' => string].
 */
function smq_quick_pick(array $recs, array $managed, string $host = SMQ_QUICK_HOST, string $user = SMQ_QUICK_USER): array {
    $recs = array_values(array_filter($recs, fn($b) => smq_rec_host($b) === strtolower($host)));
    $managed = array_values(array_filter($managed, fn($s) => smq_is_host($s, $host)));
    $out = ['pass' => null, 'port' => 1883, 'tls' => false, 'source' => ''];
    foreach ($managed as $s) if ($out['pass'] === null && ($p = bk_decrypt($s['user_pass_enc'] ?? null)) !== null && $p !== '')
        $out = ['pass' => $p, 'source' => 'MQTT & WebRTC → ' . $s['name']] + $out;
    foreach ($recs as $b) if ($out['pass'] === null && $b['username'] === $user && ($p = bk_decrypt($b['pass_enc'] ?? null)) !== null && $p !== '')
        $out = ['pass' => $p, 'source' => 'ShellMQ → ' . $b['name']] + $out;
    // porta: a cifrada, se se souber de alguma
    foreach ($recs as $b) if ($b['mqtt_tls']) return ['port' => (int)$b['mqtt_port'], 'tls' => true] + $out;
    foreach ($managed as $s) {
        $m = bk_cfg($s['mqtt_json'], bk_mqtt_defaults());
        if ($m['tls_port'] && $m['certfile'] !== '' && $m['keyfile'] !== '') return ['port' => $m['tls_port'], 'tls' => true] + $out;
        return ['port' => $m['port'], 'tls' => $m['port_tls']] + $out;
    }
    foreach ($recs as $b) return ['port' => (int)$b['mqtt_port']] + $out;
    return $out;
}
/** Script servido ao dispositivo: descarrega a última versão do GitHub e corre o install.sh dela. O resto vem em argumentos. */
function smq_install_script(string $user, string $pass): string {
    $q = fn(string $s) => "'" . str_replace("'", "'\\''", $s) . "'";
    return strtr(str_replace("\r", '', <<<'SH'
#!/usr/bin/env bash
# Gerado pelo PK: instala ou actualiza o ShellMQ. Contém a password do broker: não guardar nem partilhar.
set -euo pipefail
MQTT_USER=@USER@
MQTT_PASS=@PASS@
TMP=""
die() { echo "[PK] ERRO: $*" >&2; exit 1; }
main() {   # numa função: o bash só começa depois de ter recebido o script inteiro
    [[ $(id -u) -eq 0 ]] || die "corre com sudo (… | sudo bash -s -- …)"
    export USER="${USER:-root}"
    local c host="" port="" dev="" prev="" a old
    for c in curl tar python3 systemctl; do command -v "$c" >/dev/null || die "falta o comando $c"; done
    for a in "$@"; do
        case "$prev" in --broker) host="$a" ;; --port) port="$a" ;; --device-id) dev="$a" ;; esac
        prev="$a"
    done
    if [[ -z "$dev" && -r /opt/mole/mole.env ]]; then   # actualização: mantém o nome que o dispositivo já tinha
        old="$(sed -n 's/^MOLE_DEVICE_ID=//p' /opt/mole/mole.env | head -n 1)"
        [[ -z "$old" ]] || set -- "$@" --device-id "$old"
    fi
    if [[ -n "$host" && -n "$port" ]] && ! timeout 8 bash -c '</dev/tcp/"$0"/"$1"' "$host" "$port" 2>/dev/null; then
        echo "[PK] AVISO: não consigo ligar a $host:$port a partir deste dispositivo (firewall ou porta errada?)" >&2
    fi
    TMP="$(mktemp -d)"
    trap 'rm -rf "$TMP"' EXIT
    echo "[PK] a descarregar a última versão do ShellMQ…"
    curl -fsSL "@TGZ@" | tar -xz -C "$TMP" --strip-components=1 || die "não foi possível descarregar o ShellMQ do GitHub"
    [[ -f "$TMP/Python/install.sh" ]] || die "o repositório não tem Python/install.sh"
    bash "$TMP/Python/install.sh" --username "$MQTT_USER" --password "$MQTT_PASS" "$@" </dev/null
}
main "$@"

SH), ['@USER@' => $q($user), '@PASS@' => $q($pass), '@TGZ@' => SMQ_REPO_TGZ]);
}
