<?php
/**
 * Endpoint AJAX : champs des fiches (lib/hidefields.lib.php)
 *
 * POST token, action et :
 *  - action=toggle, ctx, label, hide=0|1 : masque ou réaffiche un champ ;
 *  - action=learn, ctx, labels[] : ajoute au catalogue les libellés rencontrés sur la fiche ;
 *  - action=setup, mode=0|1 : mode réglage de la session.
 * Réponse {ok: true} ou {ok: false, error}. Administrateurs seulement. Jeton CSRF vérifié ici
 * (NOCSRFCHECK défini, NOTOKENRENEWAL pour garder le jeton de la page).
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', '1');
}

$res = 0;
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

dol_include_once('/diamantutils/lib/hidefields.lib.php');

top_httphead('application/json');

/**
 * Réponse JSON et fin du script
 *
 * @param	int		$code	Code HTTP
 * @param	array	$data	Données
 * @return	void
 */
function diamantutils_hidefields_json($code, $data)
{
	global $db;
	http_response_code($code);
	print json_encode($data);
	$db->close();
	exit;
}

$langs->loadLangs(array('errors', 'diamantutils@diamantutils'));

if (!diamantutils_hf_enabled()) {
	diamantutils_hidefields_json(403, array('ok' => false, 'error' => $langs->transnoentitiesnoconv('DiamantutilsFeatureDisabled')));
}
if (empty($user->admin)) {
	diamantutils_hidefields_json(403, array('ok' => false, 'error' => $langs->transnoentitiesnoconv('NotEnoughPermissions')));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	diamantutils_hidefields_json(405, array('ok' => false, 'error' => 'POST'));
}
$token = GETPOST('token', 'alpha');
if ($token === '' || ($token !== currentToken() && $token !== newToken())) {
	diamantutils_hidefields_json(403, array('ok' => false, 'error' => $langs->transnoentitiesnoconv('DiamantutilsHFErrToken')));
}

$action = GETPOST('action', 'aZ09');

if ($action == 'setup') {
	$_SESSION['diamantutils_hf_setup'] = (GETPOSTINT('mode') ? 1 : 0);
	diamantutils_hidefields_json(200, array('ok' => true));
}

$ctx = GETPOST('ctx', 'aZ09');
if (!diamantutils_hf_valid_context($ctx)) {
	diamantutils_hidefields_json(400, array('ok' => false, 'error' => $langs->transnoentitiesnoconv('DiamantutilsHFErrContext')));
}

if ($action == 'toggle') {
	$label = diamantutils_hf_normalize(GETPOST('label', 'none'));
	if ($label === '') {
		diamantutils_hidefields_json(400, array('ok' => false, 'error' => $langs->transnoentitiesnoconv('DiamantutilsHFErrLabel')));
	}
	if (diamantutils_hf_set_hidden($db, $ctx, $label, GETPOSTINT('hide') > 0) < 0) {
		diamantutils_hidefields_json(500, array('ok' => false, 'error' => $db->lasterror()));
	}
	diamantutils_hidefields_json(200, array('ok' => true));
}

if ($action == 'learn') {
	$labels = array();
	$raw = GETPOST('labels', 'array:none');
	if (is_array($raw)) {
		foreach (array_slice($raw, 0, DIAMANTUTILS_HF_CATALOG_MAX) as $label) {
			$label = diamantutils_hf_normalize(is_string($label) ? $label : '');
			if ($label !== '') {
				$labels[] = $label;
			}
		}
	}
	$added = diamantutils_hf_learn($db, $ctx, $labels);
	if ($added < 0) {
		diamantutils_hidefields_json(500, array('ok' => false, 'error' => $db->lasterror()));
	}
	diamantutils_hidefields_json(200, array('ok' => true, 'added' => $added));
}

diamantutils_hidefields_json(400, array('ok' => false, 'error' => 'action'));
