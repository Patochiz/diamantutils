<?php
/**
 * Champs des fiches : masquer des champs natifs des fiches Dolibarr (commande, tiers, produit…)
 *
 * Dolibarr n'identifie pas les lignes de ses fiches (<tr><td>Libellé</td><td>Valeur</td></tr>) :
 * un champ est reconnu par son libellé affiché et par la fiche (contexte de hook).
 * Le masquage est fait dans le navigateur (js/hidefields.js) : simple confort d'affichage,
 * la donnée reste dans la page, les PDF, les listes et l'API.
 *
 * Constantes (entité courante) :
 *  - DIAMANTUTILS_HIDEFIELDS_ENABLED : 1 = fonctionnalité active ;
 *  - DIAMANTUTILS_HIDEFIELDS_<CONTEXTE> : libellés masqués, JSON ;
 *  - DIAMANTUTILS_HIDEFIELDS_CAT_<CONTEXTE> : libellés rencontrés sur la fiche (catalogue), JSON.
 * JSON encodé avec les accents échappés (\u00e9) : constante en ASCII, sans souci de charset.
 */

/** Longueur maximale d'un libellé enregistré */
define('DIAMANTUTILS_HF_LABEL_MAX', 100);

/** Nombre maximal de libellés mémorisés par fiche */
define('DIAMANTUTILS_HF_CATALOG_MAX', 200);

/**
 * Fiches gérées : contexte de hook => clé de traduction du nom de la fiche (langs du module)
 *
 * @return	array<string,string>
 */
function diamantutils_hf_contexts()
{
	$list = array();
	foreach (array('thirdpartycard', 'contactcard', 'productcard', 'propalcard', 'ordercard', 'expeditioncard', 'invoicecard',
		'ordersuppliercard', 'receptioncard', 'invoicesuppliercard', 'projectcard', 'interventioncard') as $ctx) {
		$list[$ctx] = 'DiamantutilsHFCtx_'.$ctx;
	}
	return $list;
}

/**
 * Fonctionnalité active ?
 *
 * @return	bool
 */
function diamantutils_hf_enabled()
{
	return isModEnabled('diamantutils') && getDolGlobalInt('DIAMANTUTILS_HIDEFIELDS_ENABLED') > 0;
}

/**
 * Contexte géré parmi les contextes de la page, ou ''
 *
 * @param	string[]	$contexts	Contextes de hook de la page
 * @return	string
 */
function diamantutils_hf_page_context($contexts)
{
	foreach (array_keys(diamantutils_hf_contexts()) as $ctx) {
		if (in_array($ctx, $contexts, true)) {
			return $ctx;
		}
	}
	return '';
}

/**
 * Contexte valide ?
 *
 * @param	string	$ctx	Contexte
 * @return	bool
 */
function diamantutils_hf_valid_context($ctx)
{
	return is_string($ctx) && array_key_exists($ctx, diamantutils_hf_contexts());
}

/**
 * Libellé normalisé (même règle que le JS) : texte seul, espaces réduits, « : » et « * » finaux retirés
 *
 * @param	string	$label	Libellé brut
 * @return	string			Libellé normalisé ('' si invalide)
 */
function diamantutils_hf_normalize($label)
{
	$label = html_entity_decode(strip_tags((string) $label), ENT_QUOTES, 'UTF-8');
	$label = preg_replace('/[\s\x{00A0}]+/u', ' ', $label);
	$label = preg_replace('/[\s:*]+$/u', '', trim((string) $label));
	if ($label === '' || dol_strlen($label) > DIAMANTUTILS_HF_LABEL_MAX) {
		return '';
	}
	return $label;
}

/**
 * Lit une liste de libellés en constante
 *
 * @param	string	$name	Nom de la constante
 * @return	string[]
 */
function diamantutils_hf_read_list($name)
{
	$list = json_decode(getDolGlobalString($name), true);
	if (!is_array($list)) {
		return array();
	}
	$out = array();
	foreach ($list as $label) {
		if (is_string($label) && $label !== '') {
			$out[] = $label;
		}
	}
	return array_values(array_unique($out));
}

/**
 * Enregistre une liste de libellés en constante (supprimée si vide)
 *
 * @param	DoliDB		$db		Base de données
 * @param	string		$name	Nom de la constante
 * @param	string[]	$list	Libellés
 * @return	int					>0 si OK, <0 si erreur
 */
function diamantutils_hf_write_list($db, $name, $list)
{
	global $conf;

	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	$list = array_values(array_unique($list));
	if (empty($list)) {
		$res = dolibarr_del_const($db, $name, $conf->entity);
		return ($res < 0 ? -1 : 1);
	}
	return dolibarr_set_const($db, $name, json_encode($list), 'chaine', 0, 'DiamantUtils : champs des fiches', $conf->entity);
}

/**
 * Libellés masqués d'une fiche
 *
 * @param	string	$ctx	Contexte
 * @return	string[]
 */
function diamantutils_hf_hidden($ctx)
{
	return diamantutils_hf_read_list('DIAMANTUTILS_HIDEFIELDS_'.strtoupper($ctx));
}

/**
 * Libellés rencontrés sur une fiche
 *
 * @param	string	$ctx	Contexte
 * @return	string[]
 */
function diamantutils_hf_catalog($ctx)
{
	return diamantutils_hf_read_list('DIAMANTUTILS_HIDEFIELDS_CAT_'.strtoupper($ctx));
}

/**
 * Masque ou réaffiche un champ
 *
 * @param	DoliDB	$db		Base de données
 * @param	string	$ctx	Contexte
 * @param	string	$label	Libellé normalisé
 * @param	bool	$hide	true = masquer
 * @return	int				>0 si OK, <0 si erreur
 */
function diamantutils_hf_set_hidden($db, $ctx, $label, $hide)
{
	$list = diamantutils_hf_hidden($ctx);
	if ($hide) {
		$list[] = $label;
		// Un champ masqué figure toujours dans le catalogue (pour pouvoir le réafficher)
		diamantutils_hf_learn($db, $ctx, array($label));
	} else {
		$list = array_diff($list, array($label));
	}
	return diamantutils_hf_write_list($db, 'DIAMANTUTILS_HIDEFIELDS_'.strtoupper($ctx), $list);
}

/**
 * Ajoute au catalogue les libellés rencontrés (écriture seulement s'il y a du nouveau)
 *
 * @param	DoliDB		$db			Base de données
 * @param	string		$ctx		Contexte
 * @param	string[]	$labels		Libellés normalisés
 * @return	int						Nombre de libellés ajoutés, <0 si erreur
 */
function diamantutils_hf_learn($db, $ctx, $labels)
{
	$catalog = diamantutils_hf_catalog($ctx);
	$added = 0;
	foreach ($labels as $label) {
		if ($label !== '' && !in_array($label, $catalog, true) && count($catalog) < DIAMANTUTILS_HF_CATALOG_MAX) {
			$catalog[] = $label;
			$added++;
		}
	}
	if (!$added) {
		return 0;
	}
	if (diamantutils_hf_write_list($db, 'DIAMANTUTILS_HIDEFIELDS_CAT_'.strtoupper($ctx), $catalog) < 0) {
		return -1;
	}
	return $added;
}

/**
 * Retire un libellé du catalogue (et des champs masqués)
 *
 * @param	DoliDB	$db		Base de données
 * @param	string	$ctx	Contexte
 * @param	string	$label	Libellé
 * @return	int				>0 si OK, <0 si erreur
 */
function diamantutils_hf_forget($db, $ctx, $label)
{
	$res1 = diamantutils_hf_write_list($db, 'DIAMANTUTILS_HIDEFIELDS_'.strtoupper($ctx), array_diff(diamantutils_hf_hidden($ctx), array($label)));
	$res2 = diamantutils_hf_write_list($db, 'DIAMANTUTILS_HIDEFIELDS_CAT_'.strtoupper($ctx), array_diff(diamantutils_hf_catalog($ctx), array($label)));
	return ($res1 < 0 || $res2 < 0) ? -1 : 1;
}

/**
 * Mode réglage actif pour l'utilisateur (administrateur, mémorisé dans la session)
 *
 * @return	bool
 */
function diamantutils_hf_setup_mode()
{
	global $user;
	return !empty($user->admin) && !empty($_SESSION['diamantutils_hf_setup']);
}

/**
 * Script de la fiche : configuration et js/hidefields.js
 *
 * @param	string	$ctx	Contexte de la page
 * @return	string			HTML ('' si rien à faire)
 */
function diamantutils_hf_footer_html($ctx)
{
	global $langs, $user;

	$isadmin = !empty($user->admin);
	$hidden = diamantutils_hf_hidden($ctx);
	if (empty($hidden) && !$isadmin) {
		return '';
	}

	$langs->load('diamantutils@diamantutils');
	$config = array(
		'ctx' => $ctx,
		'hidden' => $hidden,
		'admin' => $isadmin,
		'setup' => diamantutils_hf_setup_mode(),
	);
	if ($isadmin) {
		$config['catalog'] = diamantutils_hf_catalog($ctx);
		$config['url'] = dol_buildpath('/diamantutils/ajax/hidefields.php', 1);
		$config['setupurl'] = dol_buildpath('/diamantutils/admin/setup.php', 1).'?tab=hidefields';
		$config['token'] = newToken();
		$config['max'] = DIAMANTUTILS_HF_LABEL_MAX;
		$config['i18n'] = array(
			'button' => $langs->transnoentitiesnoconv('DiamantutilsHFButton'),
			'buttonOn' => $langs->transnoentitiesnoconv('DiamantutilsHFButtonOn'),
			'hide' => $langs->transnoentitiesnoconv('DiamantutilsHFHide'),
			'show' => $langs->transnoentitiesnoconv('DiamantutilsHFShow'),
			'required' => $langs->transnoentitiesnoconv('DiamantutilsHFRequired'),
			'error' => $langs->transnoentitiesnoconv('DiamantutilsHFError'),
		);
	}

	$out = '<style>tr.diamantutils-hf-hidden{display:none !important}tr.diamantutils-hf-dim>td{opacity:.4}tr.diamantutils-hf-dim>td:first-child{text-decoration:line-through}'
		.'.diamantutils-hf-button{position:fixed;right:12px;bottom:12px;z-index:50;padding:4px 10px;border-radius:4px;background:#fff;border:1px solid #bbb;opacity:.6;font-size:.9em}.diamantutils-hf-button:hover{opacity:1}</style>'."\n";
	$out .= '<script>var diamantutilsHF = '.json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';</script>'."\n";
	$out .= '<script src="'.dol_buildpath('/diamantutils/js/hidefields.js', 1).'?v=2.16"></script>'."\n";
	return $out;
}
