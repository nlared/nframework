<?php
/**
 * Endpoint de nfPrompt (includes/class.nfPrompt.php), solo POST.
 * op: ask (mensaje → respuesta, tabla y propuesta de cambios), confirm / discard (propuesta), reset (olvidar la
 * conversación). La configuración, el historial y las propuestas viven en la sesión.
 */
set_time_limit(300);
require 'include.php';
header('Cache-Control: no-store');

$text = fn (string $key) => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$id = $text('id');
try {
	$cfg = nfPrompt::sessionCfg($id, $text('token'));
} catch (RuntimeException $e) {
	http_response_code(403);
	$result = ['error' => $e->getMessage()];
	return;
}
$state = &$_SESSION['nfprompt'][$id];
$remember = function (string $q, string $a) use (&$state) {
	$state['history'][] = ['q' => mb_strimwidth($q, 0, 1500, '…'), 'a' => mb_strimwidth($a, 0, 1500, '…')];
	$state['history'] = array_slice($state['history'], -nfPrompt::HISTORY);
};

try {
	switch ($text('op')) {
		case 'ask':
			$message = trim($text('message'));
			if ($message === '' || mb_strlen($message) > 4000) {
				$result = ['error' => 'Escriba un mensaje (máximo 4000 caracteres).'];
				break;
			}
			if (!nflogAttempt('nfprompt:' . $user->_id, (int) $cfg['ratelimit'][0], (int) $cfg['ratelimit'][1])) {
				$result = ['error' => 'Alcanzó el límite de mensajes; intente más tarde.'];
				break;
			}
			$r = nfPrompt::answer($cfg, nfPrompt::openStores($cfg), $message, $cfg['history']);
			$proposal = '';
			if ($r['operations'] !== []) {
				$proposal = bin2hex(random_bytes(12));
				$state['proposals'][$proposal] = ['operations' => $r['operations'], 'expires' => time() + nfPrompt::PROPOSAL_TTL];
				$state['proposals'] = array_slice($state['proposals'], -5, null, true);
			}
			$remember($message, $r['answer'] . ($proposal !== '' ? ' [Propuesta pendiente de que el usuario la confirme]' : ''));
			$result = [
				'error' => false,
				'answer' => $r['answer'],
				'table' => $r['table'],
				'proposal' => $proposal,
				'operations' => array_map(fn ($o) => ['op' => $o['op'], 'titulo' => $o['titulo'], 'cambios' => $o['cambios']], $r['operations']),
				'model' => $r['model'],
				'usage' => $r['usage'],
			];
			break;

		case 'confirm':
		case 'discard':
			$key = $text('proposal');
			$proposal = $state['proposals'][$key] ?? null;
			unset($state['proposals'][$key]);   // de un solo uso, también si falla
			if ($proposal === null || $proposal['expires'] < time()) {
				$result = ['error' => 'La propuesta caducó o ya se atendió; pídala de nuevo.'];
				break;
			}
			if ($text('op') === 'discard') {
				$remember('(Descarté la propuesta)', 'No se aplicó ningún cambio.');
				$result = ['error' => false];
				break;
			}
			$applied = nfPrompt::apply($cfg, nfPrompt::openStores($cfg), $proposal['operations']);
			$remember('(Confirmé la propuesta)', 'Aplicado: ' . json_encode($applied, JSON_UNESCAPED_UNICODE));
			$result = ['error' => false, 'applied' => $applied];
			break;

		case 'reset':
			$state['history'] = $state['proposals'] = [];
			$result = ['error' => false];
			break;

		default:
			$result = ['error' => 'Operación no válida.'];
	}
} catch (MongoDB\Driver\Exception\Exception $e) {
	error_log('nfPrompt: ' . $e->getMessage());
	$result = ['error' => 'La base de datos no pudo completar la operación.'];
} catch (RuntimeException | InvalidArgumentException $e) {
	$details = $e instanceof nfApiException && is_array($e->details) ? ' ' . implode(' ', array_map(fn ($k, $v) => $k . ': ' . $v, array_keys($e->details), $e->details)) : '';
	$result = ['error' => $e->getMessage() . $details];
}
