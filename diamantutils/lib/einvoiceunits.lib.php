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
 *
 * Deux autres correctifs provisoires, chacun avec son option (désactivée par défaut) :
 *  - DIAMANTUTILS_EINVOICE_DISCOUNT : une ligne à prix net négatif (escompte saisi comme une ligne libre,
 *    règle BR-27) devient une remise de document (BG-20) ; les totaux de l'XML sont ajustés.
 *  - DIAMANTUTILS_EINVOICE_PARENT : l'acheteur de l'XML est la maison mère du tiers de la facture
 *    (commande passée par une agence, facture au siège), la livraison restant à l'agence.
 */

/**
 * Fonctionnalité de la facture électronique active ? (désactivée par défaut)
 *
 * @param	string	$const	Option : DIAMANTUTILS_EINVOICE_UNITS (unités, n° de TVA), _DISCOUNT (escompte), _PARENT (acheteur)
 * @return	bool
 */
function diamantutils_einvoiceunits_enabled($const = 'DIAMANTUTILS_EINVOICE_UNITS')
{
	return isModEnabled('diamantutils') && getDolGlobalInt($const) > 0;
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

/**
 * Remplace les lignes à prix net négatif par des remises de document (pur calcul, sans accès base)
 *
 * Une ligne libre à prix unitaire négatif (typiquement l'escompte pour règlement comptant) viole la
 * règle BR-27 (BT-146 ne peut pas être négatif). Elle sort des lignes et devient une remise de document
 * (BG-20), comme einvoicing le fait déjà pour une remise fixe Dolibarr : _globalDiscounts, total des
 * lignes et total des remises sont ajustés, la base d'imposition et la TVA ne changent pas. Les factures
 * d'avoir ne sont pas traitées.
 *
 * @param	array	$linesData		Lignes de l'XML, modifiées par référence
 * @param	array	$invoiceData	En-tête de l'XML, modifié par référence
 * @return	array					Lignes converties : array(numéro de ligne => montant de la remise)
 */
function diamantutils_einvoiceunits_discounts(array &$linesData, array &$invoiceData)
{
	$done = array();
	if (in_array((string) ($invoiceData['documenttypecode'] ?? ''), array('381', '503', '396', '262', '472'), true)) {
		return $done;
	}

	foreach ($linesData as $i => $ld) {
		$price = (float) ($ld['netpriceamount'] ?? 0);
		$total = (float) ($ld['lineTotalAmount'] ?? 0);
		if ($price >= 0 || $total >= 0 || (float) ($ld['billedquantity'] ?? 0) <= 0) {
			continue;
		}

		$amount = round(-$total, 2);
		$reason = trim((string) ($ld['proddesc'] ?? ''));
		if ($reason === '') {
			$reason = trim((string) ($ld['prodname'] ?? ''));
		}
		if (!isset($invoiceData['_globalDiscounts']) || !is_array($invoiceData['_globalDiscounts'])) {
			$invoiceData['_globalDiscounts'] = array();
		}
		$invoiceData['_globalDiscounts'][] = array(
			'value' => $amount,
			'reason' => ($reason !== '' ? $reason : 'REMISE'),
			'taxRate' => (float) ($ld['rateApplicablePercent'] ?? 0),
			'categoryVAT' => (string) ($ld['categoryCode'] ?? 'S'),
		);
		$invoiceData['lineTotalAmount'] = round((float) ($invoiceData['lineTotalAmount'] ?? 0) + $amount, 2);
		$invoiceData['allowanceTotalAmount'] = round((float) ($invoiceData['allowanceTotalAmount'] ?? 0) + $amount, 2);

		unset($linesData[$i]);
		$done[$i] = $amount;
	}

	return $done;
}

/**
 * Remplace l'acheteur de l'XML par la maison mère du tiers de la facture (pur calcul, sans accès base)
 *
 * Nom, adresse, SIREN, n° de TVA et identifiants de l'acheteur viennent de la maison mère ; la référence
 * acheteur (BT-10) et le reste du document ne changent pas. La livraison (BG-15) reste à l'adresse de
 * l'agence : einvoicing la recopie sinon de l'acheteur, elle est donc fixée avant le remplacement. Sans effet si l'acheteur a déjà
 * été remplacé par einvoicing (identifiant légal différent de celui du tiers de la facture).
 *
 * @param	array	$invoiceData	En-tête de l'XML, modifié par référence
 * @param	array	$parent			Maison mère : name, address, zip, town, country_code, vat, siren, siret, alias
 * @param	string	$invoicedSiren	Identifiant légal du tiers de la facture (celui qu'einvoicing a mis dans l'XML)
 * @param	string	$invoicedSiret	SIRET du tiers de la facture : identifiant BT-46 quand einvoicing est réglé sur le schéma 0009
 * @return	bool					true si l'acheteur a été remplacé
 */
function diamantutils_einvoiceunits_buyer(array &$invoiceData, array $parent, $invoicedSiren, $invoicedSiret = '')
{
	$oldid = trim((string) ($invoiceData['buyerLegalOrgId'] ?? ''));
	if (trim((string) $invoicedSiren) !== $oldid || trim((string) ($parent['siren'] ?? '')) === '') {
		return false;
	}
	$newid = trim((string) $parent['siren']);
	$strip = function ($value) {
		return preg_replace('/\s+/u', '', (string) $value);
	};

	$lines = preg_split('/\R/u', trim((string) ($parent['address'] ?? '')));
	$lines = array_values(array_filter(array_map('trim', $lines), 'strlen'));

	// La livraison reste à l'agence (ancien acheteur). Cas à couvrir :
	// - aucun contact de livraison : einvoicing recopie l'acheteur dans la livraison, donc à Rennes ;
	// - un contact de livraison existe à l'adresse de l'agence : einvoicing l'ignore car elle est identique
	//   à l'adresse du tiers, et recopie alors l'acheteur ;
	// - un contact de livraison existe à l'adresse du siège : on revient à l'agence.
	// Une livraison choisie ailleurs (entrepôt, chantier) est conservée.
	$norm = function ($value) {
		return mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $value)), 'UTF-8');
	};
	$oldship = $invoiceData['_shipFromContactShip'] ?? array();
	$atparent = !empty($oldship)
		&& $norm($oldship['zip'] ?? '') === $norm($parent['zip'] ?? '')
		&& $norm($oldship['town'] ?? '') === $norm($parent['town'] ?? '');
	if (empty($oldship) || $atparent) {
		$invoiceData['_shipFromContactShip'] = array(
			'name' => (string) ($invoiceData['buyername'] ?? ''),
			'address' => (string) ($invoiceData['buyerlineone'] ?? ''),
			'lineone' => (string) ($invoiceData['buyerlineone'] ?? ''),
			'linetwo' => (string) ($invoiceData['buyerlinetwo'] ?? ''),
			'linethree' => (string) ($invoiceData['buyerlinethree'] ?? ''),
			'zip' => (string) ($invoiceData['buyerpostcode'] ?? ''),
			'town' => (string) ($invoiceData['buyercity'] ?? ''),
			'country' => (string) ($invoiceData['buyercountry'] ?? ''),
		);
	}
	// Adresse de référence d'einvoicing pour décider s'il faut écrire une livraison distincte : le siège
	$invoiceData['_shipFromContactBill'] = array(
		'address' => (string) ($lines[0] ?? ''),
		'zip' => (string) $parent['zip'],
		'town' => (string) $parent['town'],
		'country' => (string) ($parent['country_code'] ?? ($invoiceData['buyercountry'] ?? '')),
	);

	$invoiceData['buyername'] = (string) $parent['name'];
	$invoiceData['buyerlineone'] = $lines[0] ?? '';
	$invoiceData['buyerlinetwo'] = $lines[1] ?? '';
	$invoiceData['buyerlinethree'] = $lines[2] ?? '';
	$invoiceData['buyerpostcode'] = (string) $parent['zip'];
	$invoiceData['buyercity'] = (string) $parent['town'];
	if (!empty($parent['country_code'])) {
		$invoiceData['buyercountry'] = (string) $parent['country_code'];
	}
	$invoiceData['buyervatnumber'] = $strip($parent['vat'] ?? '');
	$invoiceData['buyerLegalOrgId'] = $newid;
	$invoiceData['buyerTradingName'] = trim((string) ($parent['alias'] ?? '')) !== trim((string) $parent['name']) ? trim((string) ($parent['alias'] ?? '')) : '';
	if (!empty($invoiceData['buyerids'])) {
		$invoiceData['buyerids'] = $newid;
	}
	if (!empty($invoiceData['buyerGlobalIds']) && is_array($invoiceData['buyerGlobalIds'])) {
		$oldsiret = $strip($invoicedSiret);
		$newsiret = $strip($parent['siret'] ?? '');
		foreach ($invoiceData['buyerGlobalIds'] as $k => $g) {
			$gv = is_array($g) ? trim((string) ($g['value'] ?? '')) : '';
			if ($gv === $oldid) {
				$invoiceData['buyerGlobalIds'][$k]['value'] = $newid;
			} elseif ($oldsiret !== '' && $gv === $oldsiret) {
				// Schéma 0009 (SIRET) d'einvoicing : le SIRET du siège, jamais celui de l'agence avec l'adresse du siège
				if ($newsiret !== '') {
					$invoiceData['buyerGlobalIds'][$k]['value'] = $newsiret;
				} else {
					unset($invoiceData['buyerGlobalIds'][$k]);
				}
			}
		}
		$invoiceData['buyerGlobalIds'] = array_values($invoiceData['buyerGlobalIds']);
	}
	// Adresse électronique de l'acheteur (BT-49) bâtie sur le SIREN
	if ($oldid !== '' && !empty($invoiceData['buyerCommunicationUri']) && strpos((string) $invoiceData['buyerCommunicationUri'], $oldid) !== false) {
		$invoiceData['buyerCommunicationUri'] = str_replace($oldid, $newid, (string) $invoiceData['buyerCommunicationUri']);
	}
	// Identifiants fiscaux de l'acheteur (BT-48) s'il y en a
	if (!empty($invoiceData['buyerTaxRegistrations']) && is_array($invoiceData['buyerTaxRegistrations'])) {
		foreach ($invoiceData['buyerTaxRegistrations'] as $k => $r) {
			if (is_array($r) && ($r['type'] ?? '') === 'VA') {
				$invoiceData['buyerTaxRegistrations'][$k]['value'] = $strip($parent['vat'] ?? '');
			}
		}
	}

	return true;
}
