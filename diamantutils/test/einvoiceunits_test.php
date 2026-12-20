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
