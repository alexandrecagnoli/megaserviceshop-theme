<?php
/**
 * Megaservice — Onglet « Montabilité » de la fiche produit (back-office).
 *
 * LECTURE SEULE sur la table de montabilité : elle est rechargée par les lots
 * d'import (fichier de l'outil d'export), une saisie manuelle y serait écrasée.
 * Seule écriture possible : la case « Compatible avec toutes les motos », qui
 * modifie la liste MS_MOUNTABILITY_UNIVERSAL_REFS (configuration du module),
 * jamais touchée par un import.
 *
 * Périmètre : la montabilité ne filtre que les sous-arbres 533 (Accessoires
 * moto) et 560 (Kits). Hors de ces branches, l'onglet le dit, et signale les
 * données présentes mais inutilisées.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class MsMountabilityProductAdmin
{
    /** Au-delà, la liste des références de la famille est tronquée à l'affichage. */
    const MAX_REFS_SHOWN = 50;

    /**
     * Références de la famille : produit + déclinaisons (non vides).
     *
     * @return array<int,array{reference:string,id_product_attribute:int}>
     */
    public static function familyReferences($idProduct)
    {
        $db  = Db::getInstance();
        $out = [];
        $ref = (string) $db->getValue('SELECT `reference` FROM `' . _DB_PREFIX_ . 'product` WHERE `id_product` = ' . (int) $idProduct);
        if ($ref !== '') {
            $out[$ref] = ['reference' => $ref, 'id_product_attribute' => 0];
        }
        foreach ($db->executeS(
            'SELECT `id_product_attribute`, `reference` FROM `' . _DB_PREFIX_ . 'product_attribute`
             WHERE `id_product` = ' . (int) $idProduct . ' AND `reference` <> "" ORDER BY `id_product_attribute`'
        ) ?: [] as $r) {
            if (!isset($out[$r['reference']])) {
                $out[$r['reference']] = ['reference' => $r['reference'], 'id_product_attribute' => (int) $r['id_product_attribute']];
            }
        }

        return array_values($out);
    }

    private static function inList(array $refs)
    {
        return implode(',', array_map(static function ($r) {
            return '"' . pSQL($r) . '"';
        }, $refs));
    }

    /**
     * Catégories filtrables (533 / 560) auxquelles le produit appartient.
     *
     * @return int[]
     */
    public static function scopeRoots($idProduct, array $roots)
    {
        if (!$roots) {
            return [];
        }
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT r.`id_category`
             FROM `' . _DB_PREFIX_ . 'category_product` cp
             JOIN `' . _DB_PREFIX_ . 'category` c ON c.`id_category` = cp.`id_category`
             JOIN `' . _DB_PREFIX_ . 'category` r ON r.`id_category` IN (' . implode(',', array_map('intval', $roots)) . ')
                  AND c.`nleft` >= r.`nleft` AND c.`nright` <= r.`nright`
             WHERE cp.`id_product` = ' . (int) $idProduct
        ) ?: [];

        return array_map('intval', array_column($rows, 'id_category'));
    }

    /**
     * Données de l'onglet (sans la liste des motos, chargée à la demande).
     *
     * @return array<string,mixed>
     */
    public static function summary($idProduct, array $roots, $idLang)
    {
        $db     = Db::getInstance();
        $idProduct = (int) $idProduct;
        $family = self::familyReferences($idProduct);
        $refs   = array_column($family, 'reference');
        $live   = _DB_PREFIX_ . 'ms_mountability';
        $in     = $refs ? self::inList($refs) : '""';

        $universalRefs = array_values(array_intersect(MsMountability::universalReferences(), $refs));
        $inScope       = self::scopeRoots($idProduct, $roots);

        $byBrand = [];
        $rows    = 0;
        foreach ($db->executeS(
            'SELECT `marque`, `source`, COUNT(*) AS n FROM `' . $live . '`
             WHERE `reference` IN (' . $in . ') GROUP BY `marque`, `source` ORDER BY `marque`, `source`'
        ) ?: [] as $r) {
            $byBrand[] = ['marque' => $r['marque'], 'source' => $r['source'], 'rows' => (int) $r['n']];
            $rows += (int) $r['n'];
        }

        $motos = $rows ? (int) $db->getValue(
            'SELECT COUNT(DISTINCT mo.`id_moto`) FROM `' . $live . '` c
             JOIN `' . _DB_PREFIX_ . MsMountability::SERIAL_TABLE . '` s ON s.`serial` = c.`id_moto_constructeur`
             JOIN `' . _DB_PREFIX_ . 'ms_moto` mo ON mo.`id_moto` = s.`id_moto` AND mo.`active` = 1
             WHERE c.`reference` IN (' . $in . ')'
        ) : 0;
        $unresolved = $rows ? (int) $db->getValue(
            'SELECT COUNT(*) FROM `' . $live . '` c
             LEFT JOIN `' . _DB_PREFIX_ . MsMountability::SERIAL_TABLE . '` s ON s.`serial` = c.`id_moto_constructeur`
             WHERE c.`reference` IN (' . $in . ') AND s.`serial` IS NULL'
        ) : 0;

        // Lignes par référence de la famille (produit / déclinaison).
        $perRef = [];
        foreach ($db->executeS(
            'SELECT `reference`, COUNT(*) AS n FROM `' . $live . '` WHERE `reference` IN (' . $in . ') GROUP BY `reference`'
        ) ?: [] as $r) {
            $perRef[$r['reference']] = (int) $r['n'];
        }
        $refRows = [];
        foreach (array_slice($family, 0, self::MAX_REFS_SHOWN) as $f) {
            $refRows[] = [
                'reference' => $f['reference'],
                'kind'      => $f['id_product_attribute'] ? 'Déclinaison' : 'Produit',
                'name'      => $f['id_product_attribute']
                    ? self::combinationName($idProduct, $f['id_product_attribute'], $idLang) : '',
                'rows'      => isset($perRef[$f['reference']]) ? $perRef[$f['reference']] : 0,
                'universal' => in_array($f['reference'], $universalRefs, true),
            ];
        }

        // Lots d'import qui ont posé ces lignes.
        $lots = $rows ? ($db->executeS(
            'SELECT l.`id_lot`, l.`mode`, l.`marque`, l.`filename`, l.`date_applied`
             FROM `' . $live . '_lot` l
             WHERE l.`id_lot` IN (SELECT DISTINCT `id_lot` FROM `' . $live . '` WHERE `reference` IN (' . $in . '))
             ORDER BY l.`date_applied` DESC LIMIT 5'
        ) ?: []) : [];

        // Messages.
        $messages = [];
        $catName  = (string) $db->getValue(
            'SELECT cl.`name` FROM `' . _DB_PREFIX_ . 'product` p
             JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.`id_category` = p.`id_category_default`
                  AND cl.`id_lang` = ' . (int) $idLang . ' AND cl.`id_shop` = ' . (int) Context::getContext()->shop->id . '
             WHERE p.`id_product` = ' . $idProduct
        );
        if (!$refs) {
            $messages[] = ['type' => 'warning', 'text' => 'Ce produit n\'a pas de référence : la montabilité, qui se rattache par référence, ne peut pas s\'appliquer.'];
        }
        if (!$inScope) {
            $messages[] = $rows
                ? ['type' => 'warning', 'text' => sprintf('Incohérence : %d ligne(s) de montabilité existent, mais le produit n\'est rangé ni sous Accessoires moto (533) ni sous Kits (560). Ces données ne servent pas sur le site.', $rows)]
                : ['type' => 'info', 'text' => sprintf('Non soumis à la montabilité : seuls les Accessoires moto et les Kits sont filtrés par moto (catégorie principale : %s).', $catName !== '' ? $catName : '—')];
        } elseif ($universalRefs) {
            $messages[] = ['type' => 'info', 'text' => 'Compatible avec toutes les motos : le produit apparaît pour toute moto filtrée et sa fiche affiche « Toutes les motos ». Les lignes du fichier ci-dessous ne sont pas utilisées.'];
        } elseif (!$rows) {
            $messages[] = ['type' => 'warning', 'text' => 'Aucune montabilité : ce produit disparaît dès qu\'une moto est filtrée. La donnée vient du fichier de l\'outil d\'export, ou cochez « Compatible avec toutes les motos » si c\'est le cas.'];
        } elseif (!$motos) {
            $messages[] = ['type' => 'warning', 'text' => 'Des lignes existent, mais aucune ne correspond à une moto active du référentiel : le produit disparaît dès qu\'une moto est filtrée.'];
        }

        return [
            'id_product'     => $idProduct,
            'has_reference'  => (bool) $refs,
            'in_scope'       => (bool) $inScope,
            'scope_labels'   => array_map(static function ($id) { return $id === 533 ? 'Accessoires moto (533)' : ($id === 560 ? 'Kits (560)' : '#' . $id); }, $inScope),
            'is_universal'   => (bool) $universalRefs,
            'universal_refs' => $universalRefs,
            'rows'           => $rows,
            'by_brand'       => $byBrand,
            'motos'          => $motos,
            'unresolved'     => $unresolved,
            'refs'           => $refRows,
            'refs_total'     => count($family),
            'lots'           => $lots,
            'messages'       => $messages,
        ];
    }

    /**
     * Motos compatibles groupées par modèle, avec les références qui les
     * apportent (produit ou déclinaison).
     *
     * @return array<int,array{marque:string,model:string,type:string,years:string,count:int,refs:string}>
     */
    public static function motos($idProduct)
    {
        $refs = array_column(self::familyReferences($idProduct), 'reference');
        if (!$refs) {
            return [];
        }
        $db = Db::getInstance();
        $db->execute('SET SESSION group_concat_max_len = 65536');
        $rows = $db->executeS(
            'SELECT mo.`marque`, mo.`core_name`, mo.`nom_fr`, mo.`type`, mo.`annee`,
                    GROUP_CONCAT(DISTINCT c.`reference` ORDER BY c.`reference` SEPARATOR " ") AS refs
             FROM `' . _DB_PREFIX_ . 'ms_mountability` c
             JOIN `' . _DB_PREFIX_ . MsMountability::SERIAL_TABLE . '` s ON s.`serial` = c.`id_moto_constructeur`
             JOIN `' . _DB_PREFIX_ . 'ms_moto` mo ON mo.`id_moto` = s.`id_moto` AND mo.`active` = 1
             WHERE c.`reference` IN (' . self::inList($refs) . ')
             GROUP BY mo.`marque`, mo.`core_name`, mo.`nom_fr`, mo.`type`, mo.`annee`'
        ) ?: [];

        $groups = [];
        foreach ($rows as $r) {
            $model = $r['core_name'] !== '' ? $r['core_name'] : $r['nom_fr'];
            $key   = $r['marque'] . '|' . $model . '|' . $r['type'];
            if (!isset($groups[$key])) {
                $groups[$key] = ['marque' => $r['marque'], 'model' => $model, 'type' => (string) $r['type'], 'years' => [], 'refs' => []];
            }
            $groups[$key]['years'][(int) $r['annee']] = true;
            foreach (explode(' ', (string) $r['refs']) as $ref) {
                $groups[$key]['refs'][$ref] = true;
            }
        }
        $out = [];
        foreach ($groups as $g) {
            $years = array_keys($g['years']);
            sort($years);
            $refsG = array_keys($g['refs']);
            sort($refsG);
            $out[] = [
                'marque' => $g['marque'],
                'model'  => $g['model'],
                'type'   => $g['type'],
                'years'  => self::yearRanges($years),
                'count'  => count($years),
                'refs'   => count($refsG) > 5 ? implode(', ', array_slice($refsG, 0, 5)) . ' +' . (count($refsG) - 5) : implode(', ', $refsG),
            ];
        }
        usort($out, static function ($a, $b) {
            return [$a['marque'], strtolower($a['model']), $a['type']] <=> [$b['marque'], strtolower($b['model']), $b['type']];
        });

        return $out;
    }

    /** [2019, 2020, 2021, 2024] → « 2019–2021, 2024 ». Pure. */
    public static function yearRanges(array $years)
    {
        $years = array_values(array_unique(array_map('intval', array_filter($years))));
        sort($years);
        $parts = [];
        $start = $prev = null;
        foreach ($years as $y) {
            if ($start === null) {
                $start = $prev = $y;
                continue;
            }
            if ($y === $prev + 1) {
                $prev = $y;
                continue;
            }
            $parts[] = $start === $prev ? (string) $start : $start . '–' . $prev;
            $start = $prev = $y;
        }
        if ($start !== null) {
            $parts[] = $start === $prev ? (string) $start : $start . '–' . $prev;
        }

        return implode(', ', $parts);
    }

    /**
     * Case « Compatible avec toutes les motos ». N'écrit que si l'état change :
     *   - cochée : ajoute la référence du produit à la liste ;
     *   - décochée : retire de la liste toutes les références de la famille.
     *
     * @return string '' si rien à faire, sinon la description du changement
     */
    public static function setUniversal($idProduct, $wanted)
    {
        $family  = self::familyReferences($idProduct);
        $refs    = array_column($family, 'reference');
        $list    = MsMountability::universalReferences();
        $current = (bool) array_intersect($list, $refs);
        if ((bool) $wanted === $current || !$refs) {
            return '';
        }
        if ($wanted) {
            $list[] = $refs[0]; // référence du produit (ou de sa 1re déclinaison s'il n'en a pas)
            $change = 'ajout de ' . $refs[0];
        } else {
            $list   = array_values(array_diff($list, $refs));
            $change = 'retrait de ' . implode(', ', array_intersect(MsMountability::universalReferences(), $refs));
        }
        Configuration::updateValue(MsMountability::CONFIG_UNIVERSAL_REFS, implode("\n", MsMountability::parseReferenceList(implode("\n", $list))));
        MsMountability::resetUniversalCache();

        return $change;
    }

    private static function combinationName($idProduct, $idPa, $idLang)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT al.`name` FROM `' . _DB_PREFIX_ . 'product_attribute_combination` pac
             JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON al.`id_attribute` = pac.`id_attribute` AND al.`id_lang` = ' . (int) $idLang . '
             WHERE pac.`id_product_attribute` = ' . (int) $idPa . ' ORDER BY al.`name`'
        ) ?: [];

        return implode(' · ', array_column($rows, 'name'));
    }
}
