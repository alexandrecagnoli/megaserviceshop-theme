<?php
/**
 * Megaservice — Disponibilité produit.
 *
 * `show_price` (colonne persistante ps_product/ps_product_shop, PAS un calcul
 * dynamique) masque le prix ET le bouton d'achat quand elle vaut 0 — natif
 * PrestaShop, indépendamment de `available_for_order`, `out_of_stock` ou du
 * stock. Le module d'import du catalogue (ba_importer, alias BO « Advance
 * Importing Pro ») l'écrit à 0 sur la quasi-totalité des produits importés,
 * par un mécanisme non identifiable (pas dans son mapping de champs, pas dans
 * ses réglages généraux — code source non accessible, module tiers).
 *
 * Ce module maintient `show_price = available_for_order` : un produit
 * commandable reste visible avec son prix, un produit non commandable peut
 * légitimement le rester masqué. Deux mécanismes complémentaires, pas un pari
 * sur un seul :
 *   - un hook temps réel, qui corrige à chaque écriture produit tant que
 *     l'import passe par l'ORM PrestaShop (Product::add()/update()) ;
 *   - une resynchronisation en masse (BO + CLI), qui sert de filet si ce
 *     n'est pas le cas — un import qui écrit en SQL direct ne déclenche aucun
 *     hook ObjectModel — et qui rattrape le catalogue déjà importé.
 *
 * Contexte complet, mesures et diagnostic : docs/SPEC_disponibilite_stock.md
 * §8-11.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/MsAvailabilitySync.php';
require_once __DIR__ . '/classes/MsAvailabilityRule.php';

class Megaservice_availability extends Module
{
    public function __construct()
    {
        $this->name          = 'megaservice_availability';
        $this->tab           = 'administration';
        $this->version       = '1.1.0';
        $this->author        = 'Megaservice';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8.0.0', 'max' => _PS_VERSION_];
        $this->bootstrap     = true;

        parent::__construct();

        $this->displayName = 'Megaservice — Disponibilité produit';
        $this->description = 'Synchronise show_price sur available_for_order — évite que l\'import masque prix et bouton d\'achat sur des produits pourtant commandables.';
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('actionObjectProductAddAfter')
            && $this->registerHook('actionObjectProductUpdateAfter')
            && $this->registerHook('actionDispatcher');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Règle de disponibilité commune (MsAvailabilityRule) exposée aux gabarits
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Met la règle à disposition de TOUS les gabarits front ($msRule), y compris
     * les rendus AJAX (panier latéral, rafraîchissement de fiche) : chaque
     * requête passe par le Dispatcher. Un objet assigné, plutôt qu'une balise
     * Smarty enregistrée : un gabarit qui teste {if isset($msRule)} reste
     * compilable même si ce hook n'est pas (encore) accroché — une balise
     * inconnue casserait la compilation de toutes les fiches.
     */
    public function hookActionDispatcher($params)
    {
        if (isset($params['controller_type']) && (int) $params['controller_type'] === 2) {
            return; // back-office (Dispatcher::FC_ADMIN)
        }
        if (isset($this->context->smarty)) {
            $this->context->smarty->assign('msRule', new MsAvailabilityRule());
        }

        // Catégories non vendues en ligne (815) : blocage côté serveur, quelle que
        // soit la valeur de available_for_order écrite par les imports.
        $class = isset($params['controller_class']) ? (string) $params['controller_class'] : '';
        if ($class === 'CartController') {
            $this->refuseNotSellableCartAdd();
        } elseif ($class === 'OrderController') {
            $this->purgeNotSellableFromCart();
        }
    }

    /**
     * Ajout ou augmentation de quantité d'un produit non vendu en ligne : refusé
     * avant que le contrôleur panier ne s'exécute. Réduire ou supprimer reste permis.
     */
    private function refuseNotSellableCartAdd()
    {
        $adding = Tools::getIsset('add') || (Tools::getIsset('update') && Tools::getValue('op', 'up') !== 'down');
        if (!$adding || Tools::getIsset('delete')) {
            return;
        }
        $id = (int) Tools::getValue('id_product');
        if (!$id || !MsAvailabilityRule::isNotSellableProduct($id)) {
            return;
        }
        $msg = $this->trans('Ce produit n\'est pas vendu en ligne.', [], 'Modules.Megaserviceavailability.Shop');
        if (Tools::getValue('ajax')) {
            header('Content-Type: application/json');
            exit(json_encode(['hasError' => true, 'errors' => [$msg], 'quantity' => 0]));
        }
        Tools::redirect($this->context->link->getProductLink($id));
    }

    /**
     * Entrée du tunnel : retire du panier les produits non vendus en ligne
     * (ajoutés avant le blocage, ou par un autre chemin).
     */
    private function purgeNotSellableFromCart()
    {
        $idCart = isset($this->context->cookie->id_cart) ? (int) $this->context->cookie->id_cart : 0;
        if (!$idCart) {
            return;
        }
        $cart = new Cart($idCart);
        if (!Validate::isLoadedObject($cart) || $cart->orderExists()) {
            return;
        }
        // Lecture directe : à ce stade le panier n'est pas encore dans le contexte,
        // et Cart::getProducts() (calcul des prix) planterait.
        $lines = Db::getInstance()->executeS(
            'SELECT id_product, id_product_attribute, id_customization, id_address_delivery
             FROM ' . _DB_PREFIX_ . 'cart_product WHERE id_cart = ' . (int) $cart->id
        ) ?: [];
        $removed = [];
        foreach ($lines as $line) {
            if (MsAvailabilityRule::isNotSellableProduct((int) $line['id_product'])) {
                $removed[] = (int) $line['id_product'];
                // SQL direct : Cart::deleteProduct() recalcule les prix (même plantage).
                Db::getInstance()->delete(
                    'cart_product',
                    'id_cart = ' . (int) $cart->id . ' AND id_product = ' . (int) $line['id_product']
                    . ' AND id_product_attribute = ' . (int) $line['id_product_attribute']
                    . ' AND id_customization = ' . (int) $line['id_customization']
                );
            }
        }
        if ($removed) {
            $this->notifyRemoved(array_unique($removed));
        }
    }

    /**
     * Avertissement visible du client : déposé dans la session, PrestaShop
     * l'affiche sur la page rendue (tunnel, ou panier s'il redirige).
     */
    private function notifyRemoved(array $ids)
    {
        $lang  = (int) $this->context->language->id;
        $names = [];
        foreach ($ids as $id) {
            $names[] = Product::getProductName($id, null, $lang) ?: ('#' . $id);
        }
        $msg = $this->trans(
            'Retiré de votre panier, car non vendu en ligne : %s.',
            [implode(', ', $names)],
            'Modules.Megaserviceavailability.Shop'
        );
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $prev = isset($_SESSION['notifications']) ? (json_decode($_SESSION['notifications'], true) ?: []) : [];
            $prev['warning'] = array_merge(isset($prev['warning']) ? (array) $prev['warning'] : [], [$msg]);
            foreach (['error', 'success', 'info'] as $k) {
                $prev[$k] = isset($prev[$k]) ? (array) $prev[$k] : [];
            }
            $_SESSION['notifications'] = json_encode($prev);
        }
    }

    public function uninstall()
    {
        return parent::uninstall();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Hook temps réel
    // ─────────────────────────────────────────────────────────────────────────

    public function hookActionObjectProductAddAfter($params)
    {
        $this->syncFromHookParams($params);
    }

    public function hookActionObjectProductUpdateAfter($params)
    {
        $this->syncFromHookParams($params);
    }

    private function syncFromHookParams($params)
    {
        if (empty($params['object']) || !($params['object'] instanceof Product)) {
            return;
        }
        MsAvailabilitySync::syncProduct((int) $params['object']->id);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Back-office : resynchronisation manuelle + self-heal des hooks
    // ─────────────────────────────────────────────────────────────────────────

    public function getContent()
    {
        $out = '';

        // Self-heal : cf. même pattern dans megaservice_mountability. Un
        // install() historique aurait pu échouer avant l'enregistrement des
        // hooks ; un passage sur cet écran les raccroche sans réinstaller.
        $healed = [];
        foreach (['actionObjectProductAddAfter', 'actionObjectProductUpdateAfter', 'actionDispatcher'] as $h) {
            if (!$this->isRegisteredInHook($h)) {
                $this->registerHook($h);
                $healed[] = $h;
            }
        }
        if ($healed) {
            $out .= $this->displayConfirmation(
                $this->l('Hooks ré-enregistrés : ') . implode(', ', $healed)
            );
        }

        if (Tools::isSubmit('submitMsAchatSurCommande')) {
            Configuration::updateValue(MsAvailabilityRule::CONFIG_SWITCH, (int) Tools::getValue('ms_achat_sur_commande') ? 1 : 0);
            $out .= $this->displayConfirmation($this->l('Interrupteur enregistré.'));
        }

        if (Tools::isSubmit('submitMsAvailabilitySyncAll')) {
            $out .= $this->handleSyncAll();
        }

        return $out . $this->renderForm();
    }

    private function handleSyncAll()
    {
        $r = MsAvailabilitySync::syncAll();

        return $this->displayConfirmation(sprintf(
            $this->l('Resynchronisation terminée — %d produits étaient incohérents ; %d lignes ps_product et %d lignes ps_product_shop corrigées.'),
            $r['incoherents_avant'], $r['ps_product_corriges'], $r['ps_product_shop_corriges']
        ));
    }

    private function renderForm()
    {
        $db = Db::getInstance();
        $incoherents = (int) $db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product` WHERE `show_price` != `available_for_order`'
        );

        $status = $incoherents > 0
            ? '<p class="alert alert-warning">' . sprintf(
                $this->l('%d produits ont actuellement show_price ≠ available_for_order.'),
                $incoherents
            ) . '</p>'
            : '<p class="alert alert-success">' . $this->l('Tout le catalogue est cohérent (show_price = available_for_order).') . '</p>';

        $on = (bool) Configuration::get(MsAvailabilityRule::CONFIG_SWITCH);
        $switch = '<div class="panel">
            <h3><i class="icon-shopping-cart"></i> ' . $this->l('Achat sur commande et précommande') . '</h3>
            <p class="alert ' . ($on ? 'alert-success">' . $this->l('ACTIVÉ') : 'alert-warning">' . $this->l('DÉSACTIVÉ')) . '</p>
            <p>' . $this->l('Activé : une pièce en stock constructeur ou en précommande (date constructeur connue) est commandable, sur les fiches produit ET depuis les planches de microfiches. Désactivé : comportement d\'avant le 24/12/2026 — précommande bloquée, achat depuis une planche seulement en stock magasin. Effet immédiat, sans redéploiement.') . '</p>
            <form method="post">
                <input type="hidden" name="ms_achat_sur_commande" value="' . ($on ? 0 : 1) . '">
                <button type="submit" name="submitMsAchatSurCommande" class="btn ' . ($on ? 'btn-default' : 'btn-primary') . '">'
                    . ($on ? $this->l('Désactiver') : $this->l('Activer')) . '</button>
            </form>
        </div>';

        return $switch . '<div class="panel">
            <h3><i class="icon-refresh"></i> ' . $this->l('Disponibilité produit') . '</h3>
            ' . $status . '
            <p>' . $this->l('Le hook temps réel corrige chaque produit à l\'écriture. Ce bouton rattrape le catalogue déjà importé, ou sert de filet si un import n\'a pas déclenché le hook (écriture SQL directe hors ORM PrestaShop).') . '</p>
            <form method="post">
                <button type="submit" name="submitMsAvailabilitySyncAll" class="btn btn-default">
                    <i class="process-icon-refresh"></i> ' . $this->l('Resynchroniser tout le catalogue') . '
                </button>
            </form>
        </div>';
    }
}
