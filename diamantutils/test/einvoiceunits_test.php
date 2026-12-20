<?php
/**
 * Tests des unités de la facture électronique (diamantutils_einvoiceunits_unece / _apply)
 *
 * Script autonome, sans PHPUnit ni Composer, à ouvrir dans le navigateur par un administrateur :
 *   /custom/diamantutils/test/einvoiceunits_test.php
 * Aucune lecture ni écriture en base : seules les fonctions de calcul sont appelées.
 */

$res = 0;
$res = @include "../../main.inc.php";
if (!$res) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

if (!$user->admin) {
	accessforbidden();
}

dol_include_once('/diamantutils/lib/einvoiceunits.lib.php');

$results = array();

// Conversion des unités Dolibarr : array(nom, code, libellé court, attendu)
$unece = array(
	array('m²', 'M2', 'm²', 'MTK'),
	array('Mètre', 'M', 'm', 'MTR'),
	array('Mètre linéaire (code ML)', 'ML', 'ml', 'MTR'),
	array('Mètre linéaire (code inconnu, libellé ml)', 'XYZ', 'ml', 'MTR'),
	array('Tonne', 'T', 't', 'TNE'),
	array('Kilogramme', 'kg', 'kg', 'KGM'),
	array('Pièce', 'P', 'p', ''),
	array('Vide', '', '', ''),
);
foreach ($unece as $c) {
	$got = diamantutils_einvoiceunits_unece($c[1], $c[2]);
	$results[] = array($c[0], $c[3], $got, $got === $c[3]);
}

// Application aux lignes : facture type FA2603-0001 (ligne de libellé, m², ml, pièces)
$lines = array(
	1 => array('prodsellerid' => '', 'billedquantity' => 1, 'billedquantityunitcode' => 'C62'),
	2 => array('prodsellerid' => 'MO_300', 'billedquantity' => 12, 'billedquantityunitcode' => 'C62'),
	3 => array('prodsellerid' => 'Coulisse', 'billedquantity' => 18, 'billedquantityunitcode' => 'C62'),
	4 => array('prodsellerid' => 'Cales', 'billedquantity' => 60, 'billedquantityunitcode' => 'C62'),
	5 => array('prodsellerid' => 'Deja', 'billedquantity' => 2, 'billedquantityunitcode' => 'KGM'),
);
$invoice = array(
	array('ref' => 'MO_300', 'qty' => 12, 'unit' => 'MTK'),
	array('ref' => 'Coulisse', 'qty' => 18, 'unit' => 'MTR'),
	array('ref' => 'Cales', 'qty' => 60, 'unit' => ''),
	array('ref' => 'Deja', 'qty' => 2, 'unit' => 'TNE'),
);
$changed = diamantutils_einvoiceunits_apply($lines, $invoice);
$results[] = array('Ligne en m² corrigée', 'MTK', $lines[2]['billedquantityunitcode'], $lines[2]['billedquantityunitcode'] === 'MTK');
$results[] = array('Ligne en ml corrigée', 'MTR', $lines[3]['billedquantityunitcode'], $lines[3]['billedquantityunitcode'] === 'MTR');
$results[] = array('Ligne sans unité laissée en C62', 'C62', $lines[4]['billedquantityunitcode'], $lines[4]['billedquantityunitcode'] === 'C62');
$results[] = array('Ligne de libellé laissée en C62', 'C62', $lines[1]['billedquantityunitcode'], $lines[1]['billedquantityunitcode'] === 'C62');
$results[] = array('Unité déjà choisie par einvoicing intacte', 'KGM', $lines[5]['billedquantityunitcode'], $lines[5]['billedquantityunitcode'] === 'KGM');
$results[] = array('Nombre de lignes corrigées', '2', (string) count($changed), count($changed) === 2);

// Deux lignes de même référence et de même quantité, unités différentes : prises dans l'ordre
$lines2 = array(
	1 => array('prodsellerid' => 'A', 'billedquantity' => 3, 'billedquantityunitcode' => 'C62'),
	2 => array('prodsellerid' => 'A', 'billedquantity' => 3, 'billedquantityunitcode' => 'C62'),
);
diamantutils_einvoiceunits_apply($lines2, array(array('ref' => 'A', 'qty' => 3, 'unit' => 'MTR'), array('ref' => 'A', 'qty' => 3, 'unit' => 'MTK')));
$results[] = array('Lignes identiques : première', 'MTR', $lines2[1]['billedquantityunitcode'], $lines2[1]['billedquantityunitcode'] === 'MTR');
$results[] = array('Lignes identiques : seconde', 'MTK', $lines2[2]['billedquantityunitcode'], $lines2[2]['billedquantityunitcode'] === 'MTK');

// N° de TVA : espaces retirés, SIREN (FC) et autres valeurs intacts
$inv = array(
	'sellervatnumber' => 'FR 41 420 510 950',
	'buyervatnumber' => 'FR63898935101',
	'sellerTaxRegistations' => array(array('type' => 'VA', 'value' => 'FR 41 420 510 950'), array('type' => 'FC', 'value' => '420 510 950')),
	'buyerTaxRegistations' => array(array('type' => 'VA', 'value' => 'FR63898935101')),
);
$nbvat = diamantutils_einvoiceunits_vat($inv);
$results[] = array('TVA vendeur sans espace', 'FR41420510950', $inv['sellervatnumber'], $inv['sellervatnumber'] === 'FR41420510950');
$results[] = array('TVA client déjà propre', 'FR63898935101', $inv['buyervatnumber'], $inv['buyervatnumber'] === 'FR63898935101');
$results[] = array('Identifiant VA du vendeur', 'FR41420510950', $inv['sellerTaxRegistations'][0]['value'], $inv['sellerTaxRegistations'][0]['value'] === 'FR41420510950');
$results[] = array('SIREN (FC) non modifié', '420 510 950', $inv['sellerTaxRegistations'][1]['value'], $inv['sellerTaxRegistations'][1]['value'] === '420 510 950');
$results[] = array('Valeurs modifiées', '2', (string) $nbvat, $nbvat === 2);

// Escompte : ligne à prix négatif => remise de document (facture type FA2604-0011)
$dlines = array(
	1 => array('prodsellerid' => 'MO_300', 'billedquantity' => 12, 'netpriceamount' => 495.975, 'lineTotalAmount' => 5951.70, 'categoryCode' => 'S', 'rateApplicablePercent' => '20.00'),
	2 => array('prodsellerid' => 'ESCOMPTE', 'billedquantity' => 1, 'netpriceamount' => -29.76, 'lineTotalAmount' => -29.76, 'categoryCode' => 'S', 'rateApplicablePercent' => '20.00', 'prodname' => 'ESCOMPTE', 'proddesc' => 'Escompte 0,5% (TVA 20,00%)'),
	3 => array('prodsellerid' => 'AV', 'billedquantity' => -2, 'netpriceamount' => 10, 'lineTotalAmount' => -20, 'categoryCode' => 'S', 'rateApplicablePercent' => '20.00'),
);
$dinv = array('documenttypecode' => '380', 'lineTotalAmount' => 5921.94, 'allowanceTotalAmount' => 0.0, 'taxBasisTotalAmount' => 5921.94, '_globalDiscounts' => array());
$dres = diamantutils_einvoiceunits_discounts($dlines, $dinv);
$results[] = array('Escompte : ligne retirée', '2', implode(',', array_keys($dres)), array_keys($dres) === array(2));
$results[] = array('Escompte : lignes restantes', '1,3', implode(',', array_keys($dlines)), array_keys($dlines) === array(1, 3));
$results[] = array('Escompte : total des lignes', '5951.7', (string) $dinv['lineTotalAmount'], abs($dinv['lineTotalAmount'] - 5951.70) < 0.001);
$results[] = array('Escompte : total des remises', '29.76', (string) $dinv['allowanceTotalAmount'], abs($dinv['allowanceTotalAmount'] - 29.76) < 0.001);
$results[] = array('Escompte : base d\'imposition inchangée', '5921.94', (string) $dinv['taxBasisTotalAmount'], abs($dinv['taxBasisTotalAmount'] - 5921.94) < 0.001);
$results[] = array('Escompte : BT-110 = lignes - remises', '5921.94', (string) round($dinv['lineTotalAmount'] - $dinv['allowanceTotalAmount'], 2), abs(($dinv['lineTotalAmount'] - $dinv['allowanceTotalAmount']) - $dinv['taxBasisTotalAmount']) < 0.001);
$results[] = array('Escompte : remise de document (montant, TVA)', '29.76 / 20', $dinv['_globalDiscounts'][0]['value'].' / '.$dinv['_globalDiscounts'][0]['taxRate'], $dinv['_globalDiscounts'][0]['value'] == 29.76 && $dinv['_globalDiscounts'][0]['taxRate'] == 20.0);
$results[] = array('Escompte : motif', 'Escompte 0,5% (TVA 20,00%)', $dinv['_globalDiscounts'][0]['reason'], $dinv['_globalDiscounts'][0]['reason'] === 'Escompte 0,5% (TVA 20,00%)');
$results[] = array('Avoir (quantité négative, prix positif) intact', '3', isset($dlines[3]) ? '3' : '-', isset($dlines[3]));
$credit = array('documenttypecode' => '381', 'lineTotalAmount' => 0, 'allowanceTotalAmount' => 0);
$clines = array(1 => array('billedquantity' => 1, 'netpriceamount' => -5, 'lineTotalAmount' => -5));
$cres = diamantutils_einvoiceunits_discounts($clines, $credit);
$results[] = array('Facture d\'avoir non traitée', '0', (string) count($cres), count($cres) === 0 && isset($clines[1]));

// Acheteur = maison mère
$binv = array(
	'buyername' => 'LANGLOIS SOBRETI 14', 'buyerids' => '749200014', 'buyerlineone' => '2 rue Paul le Caer', 'buyerlinetwo' => '', 'buyerlinethree' => '',
	'buyerpostcode' => '14400', 'buyercity' => 'BAYEUX', 'buyercountry' => 'FR', 'buyervatnumber' => 'FR11749200014',
	'buyerLegalOrgId' => '749200014', 'buyerGlobalIds' => array(array('schemeID' => '0225', 'value' => '749200014')),
	'buyerCommunicationUri' => '749200014', 'buyerReference' => 'ALDI CARENTAN LES MARAIS 50', 'buyerTradingName' => '',
);
$parent = array('name' => 'LANGLOIS SOBRETI 35', 'address' => "ZI Sud Est\n23 Rue Frébardière CS 16329", 'zip' => '35063', 'town' => 'RENNES Cedex', 'country_code' => 'FR', 'vat' => 'FR 70 749 200 051', 'siren' => '749200051', 'alias' => '');
$ok = diamantutils_einvoiceunits_buyer($binv, $parent, '749200014');
$results[] = array('Acheteur : remplacé', 'oui', $ok ? 'oui' : 'non', $ok === true);
$results[] = array('Acheteur : nom et ville', 'LANGLOIS SOBRETI 35 / RENNES Cedex', $binv['buyername'].' / '.$binv['buyercity'], $binv['buyername'] === 'LANGLOIS SOBRETI 35' && $binv['buyercity'] === 'RENNES Cedex');
$results[] = array('Acheteur : adresse sur deux lignes', 'ZI Sud Est | 23 Rue Frébardière CS 16329', $binv['buyerlineone'].' | '.$binv['buyerlinetwo'], $binv['buyerlineone'] === 'ZI Sud Est' && $binv['buyerlinetwo'] === '23 Rue Frébardière CS 16329');
$results[] = array('Acheteur : TVA sans espace', 'FR70749200051', $binv['buyervatnumber'], $binv['buyervatnumber'] === 'FR70749200051');
$results[] = array('Acheteur : SIREN partout', '749200051', $binv['buyerLegalOrgId'].' '.$binv['buyerGlobalIds'][0]['value'].' '.$binv['buyerids'].' '.$binv['buyerCommunicationUri'], $binv['buyerLegalOrgId'] === '749200051' && $binv['buyerGlobalIds'][0]['value'] === '749200051' && $binv['buyerids'] === '749200051' && $binv['buyerCommunicationUri'] === '749200051');
$results[] = array('Acheteur : référence de commande intacte', 'ALDI CARENTAN LES MARAIS 50', $binv['buyerReference'], $binv['buyerReference'] === 'ALDI CARENTAN LES MARAIS 50');
$results[] = array('Livraison : reste à l\'agence', 'LANGLOIS SOBRETI 14 / 14400', ($binv['_shipFromContactShip']['name'] ?? '').' / '.($binv['_shipFromContactShip']['zip'] ?? ''), ($binv['_shipFromContactShip']['name'] ?? '') === 'LANGLOIS SOBRETI 14' && ($binv['_shipFromContactShip']['zip'] ?? '') === '14400' && ($binv['_shipFromContactShip']['town'] ?? '') === 'BAYEUX' && ($binv['_shipFromContactShip']['lineone'] ?? '') === '2 rue Paul le Caer');
$results[] = array('Livraison : adresse de facturation = siège', '35063 / RENNES Cedex', ($binv['_shipFromContactBill']['zip'] ?? '').' / '.($binv['_shipFromContactBill']['town'] ?? ''), ($binv['_shipFromContactBill']['zip'] ?? '') === '35063' && ($binv['_shipFromContactBill']['town'] ?? '') === 'RENNES Cedex');
$bshipped = array('buyerLegalOrgId' => '749200014', 'buyername' => 'AGENCE', 'buyercountry' => 'FR', '_shipFromContactShip' => array('name' => 'ENTREPOT', 'zip' => '29200', 'country' => 'FR'));
diamantutils_einvoiceunits_buyer($bshipped, $parent, '749200014');
$results[] = array('Livraison déjà choisie (contact) : intacte', 'ENTREPOT', (string) $bshipped['_shipFromContactShip']['name'], $bshipped['_shipFromContactShip']['name'] === 'ENTREPOT');
$bs1 = array('buyerLegalOrgId' => '749200014', 'buyername' => 'AGENCE 14', 'buyerpostcode' => '14400', 'buyercity' => 'BAYEUX', 'buyercountry' => 'FR', '_shipFromContactShip' => array('name' => 'AGENCE 14', 'zip' => '14400', 'town' => 'BAYEUX', 'country' => 'FR'));
diamantutils_einvoiceunits_buyer($bs1, $parent, '749200014');
$results[] = array('Livraison : contact à l\'agence, référence = siège', '14400 / 35063', $bs1['_shipFromContactShip']['zip'].' / '.$bs1['_shipFromContactBill']['zip'], $bs1['_shipFromContactShip']['zip'] === '14400' && $bs1['_shipFromContactBill']['zip'] === '35063');
$bs2 = array('buyerLegalOrgId' => '749200014', 'buyername' => 'AGENCE 14', 'buyerpostcode' => '14400', 'buyercity' => 'BAYEUX', 'buyercountry' => 'FR', '_shipFromContactShip' => array('name' => 'SIEGE', 'zip' => '35063', 'town' => 'RENNES Cedex', 'country' => 'FR'));
diamantutils_einvoiceunits_buyer($bs2, $parent, '749200014');
$results[] = array('Livraison : contact au siège, retour à l\'agence', '14400', (string) $bs2['_shipFromContactShip']['zip'], $bs2['_shipFromContactShip']['zip'] === '14400');
$binv2 = array('buyerLegalOrgId' => '749200051', 'buyername' => 'DEJA SIEGE');
$ok2 = diamantutils_einvoiceunits_buyer($binv2, $parent, '749200014');
$results[] = array('Acheteur déjà remplacé par einvoicing : intact', 'non', $ok2 ? 'oui' : 'non', $ok2 === false && $binv2['buyername'] === 'DEJA SIEGE');
$binv3 = array('buyerLegalOrgId' => '749200014', 'buyername' => 'AGENCE');
$parent2 = $parent;
$parent2['siren'] = '';
$ok3 = diamantutils_einvoiceunits_buyer($binv3, $parent2, '749200014');
$results[] = array('Maison mère sans SIREN : intact', 'non', $ok3 ? 'oui' : 'non', $ok3 === false && $binv3['buyername'] === 'AGENCE');

// Schéma 0009 d'einvoicing (BT-46 = SIRET) : le SIRET du siège remplace celui de l'agence
$sinv = array('buyerLegalOrgId' => '749200014', 'buyerids' => '749200014', 'buyerGlobalIds' => array(array('schemeID' => '0009', 'value' => '74920001400169')));
$sparent = $parent;
$sparent['siren'] = '749200051';
$sparent['siret'] = '749 200 051 00151';
diamantutils_einvoiceunits_buyer($sinv, $sparent, '749200014', '749 200 014 00169');
$results[] = array('Schéma 0009 : SIRET du siège', '74920005100151', (string) $sinv['buyerGlobalIds'][0]['value'], ($sinv['buyerGlobalIds'][0]['value'] ?? '') === '74920005100151');
$sinv2 = array('buyerLegalOrgId' => '749200014', 'buyerids' => '749200014', 'buyerGlobalIds' => array(array('schemeID' => '0009', 'value' => '74920001400169')));
$sparent['siret'] = '';
diamantutils_einvoiceunits_buyer($sinv2, $sparent, '749200014', '74920001400169');
$results[] = array('Schéma 0009 : siège sans SIRET, identifiant de l\'agence retiré', '0', (string) count($sinv2['buyerGlobalIds']), count($sinv2['buyerGlobalIds']) === 0);

llxHeader('', 'DiamantUtils - Tests des unités de la facture électronique');
print load_fiche_titre('DiamantUtils - Tests des unités de la facture électronique', '', 'generic');

$nbok = 0;
$nbko = 0;
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>Test</td><td>Attendu</td><td>Obtenu</td><td class="center">Résultat</td></tr>';
foreach ($results as $r) {
	$r[3] ? $nbok++ : $nbko++;
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($r[0]).'</td><td><code>'.dol_escape_htmltag($r[1]).'</code></td><td><code>'.dol_escape_htmltag($r[2]).'</code></td>';
	print '<td class="center">'.($r[3] ? img_picto('', 'tick').' OK' : img_warning().' <span class="error">ÉCHEC</span>').'</td></tr>';
}
print '</table>';
print '<br><div class="'.($nbko ? 'error' : 'ok').'"><strong>'.$nbok.' OK, '.$nbko.' échec(s)</strong></div>';

llxFooter();
$db->close();
