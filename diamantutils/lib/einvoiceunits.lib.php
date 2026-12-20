<?php
/**
 * Code unité des lignes de la facture électronique (module einvoicing, BT-130)
 *
 * Le module einvoicing écrit « C62 » (pièce) sur toutes les lignes, quelle que soit l'unité du produit
 * (lib/buildinvoicelines.inc.php, billedquantityunitcode). Cette fonction corrige les lignes restées en
 * C62 depuis le hook beforeEinvoiceXmlBuild (contexte einvoicegeneration) du module einvoicing, sans
 * modifier celui-ci : une mise à jour d'einvoicing ne l'écrase donc pas. Une ligne dont einvoicing a
 * déjà choisi une autre unité n'est jamais touchée. Désactiver l'option suffit si einvoicing gère un
 * jour les unités.
 *
 * Même hook : les n° de TVA (BT-31, BT-48) sont écrits sans espace (« FR41420510950 » et non
 * « FR 41 420 510 950 »), comme le demandent les validateurs ; Dolibarr les saisit avec espaces.
 */

/**
 * Fonctionnalité « Unités de la facture électronique » active ? (désactivée par défaut)
 *
 * @return	bool
 */
function diamantutils_einvoiceunits_enabled()
{
	return isModEnabled('diamantutils') && getDolGlobalInt('DIAMANTUTILS_EINVOICE_UNITS') > 0;
}

/**
 * Code UN/ECE Rec 20 d'une unité Dolibarr (c_units)
 *
 * Le code Dolibarr est cherché d'abord, puis le libellé court (« ml », « m² »…).
 *
 * @param	string	$code			Code de l'unité Dolibarr (c_units.code)
 * @param	string	$shortlabel		Libellé court de l'unité Dolibarr (c_units.short_label)
 * @return	string					Code UN/ECE, '' si l'unité est inconnue
 */
function diamantutils_einvoiceunits_unece($code, $shortlabel = '')
{
	$bycode = array(
		'T' => 'TNE', 'KG' => 'KGM', 'G' => 'GRM', 'MG' => 'MGM',
		'M' => 'MTR', 'ML' => 'MTR', 'DM' => 'DMT', 'CM' => 'CMT', 'MM' => 'MMT',
		'M2' => 'MTK', 'M3' => 'MTQ', 'L' => 'LTR', 'H' => 'HUR', 'D' => 'DAY',
	);
	$byshort = array('ML' => 'MTR', 'M' => 'MTR', 'M2' => 'MTK', 'M²' => 'MTK', 'M3' => 'MTQ', 'M³' => 'MTQ', 'T' => 'TNE', 'KG' => 'KGM');

	$code = strtoupper(trim((string) $code));
	$shortlabel = strtoupper(trim((string) $shortlabel));
	if ($code !== '' && isset($bycode[$code])) {
		return $bycode[$code];
	}
	if ($shortlabel !== '' && isset($byshort[$shortlabel])) {
		return $byshort[$shortlabel];
	}
	return '';
}

/**
 * Corrige les codes unité des lignes de l'XML (pur calcul, sans accès base)
 *
 * Les lignes de linesData ne portent pas le rowid de la ligne de facture, et les sous-totaux ou remises
 * globales n'y figurent pas : elles sont rapprochées des lignes de la facture par référence produit
 * et quantité, dans l'ordre (une ligne de facture ne sert qu'une fois).
 *
 * @param	array	$linesData		Lignes de l'XML (linesData d'einvoicing), modifiées par référence
 * @param	array	$invoicelines	Lignes de la facture : array(array('ref' => , 'qty' => , 'unit' => code UN/ECE ou ''))
 * @return	array					Corrections : array(numéro de ligne => array('ref' => , 'unit' => ))
 */
function diamantutils_einvoiceunits_apply(array &$linesData, array $invoicelines)
{
	$changed = array();

	$pool = array();
	foreach ($invoicelines as $line) {
		if (!empty($line['unit'])) {
			$pool[] = $line;
		}
	}

	foreach ($linesData as $i => $ld) {
		if (($ld['billedquantityunitcode'] ?? '') !== 'C62') {
			continue;	// unité déjà choisie par einvoicing : on n'y touche pas
		}
		foreach ($pool as $k => $cand) {
			if ((string) $cand['ref'] === (string) ($ld['prodsellerid'] ?? '') && abs((float) $cand['qty'] - (float) ($ld['billedquantity'] ?? 0)) < 0.00001) {
				$linesData[$i]['billedquantityunitcode'] = $cand['unit'];
				$changed[$i] = array('ref' => (string) $cand['ref'], 'unit' => $cand['unit']);
				unset($pool[$k]);
				break;
			}
		}
	}

	return $changed;
}

/**
 * Table des unités Dolibarr : rowid => code UN/ECE ('' si inconnue)
 *
 * @param	DoliDB	$db		Base
 * @return	array
 */
function diamantutils_einvoiceunits_map($db)
{
	$map = array();
	$resql = $db->query("SELECT rowid, code, short_label FROM ".MAIN_DB_PREFIX."c_units");
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$map[(int) $obj->rowid] = diamantutils_einvoiceunits_unece($obj->code, $obj->short_label);
		}
		$db->free($resql);
	}
	return $map;
}

/**
 * Retire les espaces des n° de TVA de l'XML (pur calcul, sans accès base)
 *
 * Touche sellervatnumber, buyervatnumber et les identifiants fiscaux de type VA (sellerTaxRegistations,
 * buyerTaxRegistations : clés écrites ainsi dans einvoicing). Les identifiants d'un autre type (FC : SIREN)
 * ne sont pas modifiés.
 *
 * @param	array	$invoiceData	Données de l'en-tête (invoiceData d'einvoicing), modifiées par référence
 * @return	int						Nombre de valeurs modifiées
 */
function diamantutils_einvoiceunits_vat(array &$invoiceData)
{
	$nb = 0;
	$strip = function ($value) {
		return preg_replace('/\s+/u', '', (string) $value);
	};

	foreach (array('sellervatnumber', 'buyervatnumber') as $key) {
		if (isset($invoiceData[$key]) && is_string($invoiceData[$key]) && $strip($invoiceData[$key]) !== $invoiceData[$key]) {
			$invoiceData[$key] = $strip($invoiceData[$key]);
			$nb++;
		}
	}
	foreach (array('sellerTaxRegistations', 'buyerTaxRegistations') as $key) {
		if (empty($invoiceData[$key]) || !is_array($invoiceData[$key])) {
			continue;
		}
		foreach ($invoiceData[$key] as $i => $registration) {
			if (is_array($registration) && ($registration['type'] ?? '') === 'VA' && isset($registration['value']) && $strip($registration['value']) !== $registration['value']) {
				$invoiceData[$key][$i]['value'] = $strip($registration['value']);
				$nb++;
			}
		}
	}

	return $nb;
}
