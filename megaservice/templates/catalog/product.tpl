{extends file=$layout}

{block name='head' append}
  <meta property="og:type" content="product">
  {if $product.cover}
    <meta property="og:image" content="{$product.cover.large.url}">
  {/if}
  {if $product.show_price}
    <meta property="product:pretax_price:amount" content="{$product.price_tax_exc}">
    <meta property="product:pretax_price:currency" content="{$currency.iso_code}">
    <meta property="product:price:amount" content="{$product.price_amount}">
    <meta property="product:price:currency" content="{$currency.iso_code}">
  {/if}
{/block}

{block name='head_microdata_special'}
  {include file='_partials/microdata/product-jsonld.tpl'}
{/block}

{block name='content'}
<div class="ms-product js-product-container" id="main">
  <meta content="{$product.url}">

  {* ── Zone principale : images + infos ── *}
  <div class="ms-container">
  <div class="ms-product__top">

    {* Colonne gauche — images *}
    <div class="ms-product__gallery">
      {block name='product_cover_thumbnails'}
        {include file='catalog/_partials/product-cover-thumbnails.tpl'}
      {/block}
    </div>

    {* Colonne droite — infos *}
    <div class="ms-product__info">

      {* Bandeau "Compatible avec [moto]" — seulement si la montabilité le confirme
         ($ms_moto_compatible, cf. ProductController). Affichage final gated par
         body.has-moto-selected (model-selector.js). *}
      {if isset($ms_show_powerparts_tabs) && $ms_show_powerparts_tabs && isset($ms_moto_compatible) && $ms_moto_compatible}
      <div class="ms-product__compat-banner">
        <span>
          {l s='Compatible avec' d='Shop.Theme.Catalog'}
          <strong class="js-model-current-name"></strong>
        </span>
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <path d="M5 12L10 17L20 7" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </div>
      {/if}

      <div class="ms-product__identity">
        <h1 class="ms-product__name">{$product.name}</h1>

        {if isset($product.reference_to_display) && $product.reference_to_display neq ''}
          {* La valeur est dans son propre span : changer de déclinaison (Taille,
             Couleur...) ne doit mettre à jour QUE la référence, jamais retraduire
             le libellé. Cf. product.js pour la mise à jour au changement. *}
          <p class="ms-product__reference">{l s='Référence' d='Shop.Theme.Catalog'} : <span class="js-product-reference-value">{$product.reference_to_display}</span></p>
        {/if}

        {if $product.description_short}
          <div class="ms-product__desc">{$product.description_short nofilter}</div>
        {/if}

        {* État de disponibilité à 4 valeurs — cf. docs/SPEC_disponibilite_stock.md
           et le même mécanisme sur la card (catalog/_partials/miniatures/product.tpl). *}
        {* $product.availability (natif) confond deux cas sous 'available' — vu dans
           ProductLazyArray::addQuantityInformation() : le cas 1 (stock magasin
           reel, quantity suffisante) ET le cas 2 (quantity=0 mais allow_oosp,
           donc commandable via stock constructeur) donnent TOUS LES DEUX
           availability='available'. Seul $product.quantity (brut) les distingue
           fiablement — on ne peut pas se fier au texte calcule pour ca. *}
        {if $product.quantity > 0}
          {if $product.availability == 'last_remaining_items'}
            {assign var='msAvailability' value='last_remaining_items'}
          {else}
            {assign var='msAvailability' value='available'}
          {/if}
        {elseif $product.add_to_cart_url}
          {assign var='msAvailability' value='backorder'}
        {else}
          {assign var='msAvailability' value='out_of_stock'}
        {/if}

        {* Commandabilite reelle, distincte du texte : une date de reassort ANNONCEE
           mais pas encore ATTEINTE (future) veut dire "pas encore en stock" — pas de
           precommande, bouton desactive malgre add_to_cart_url. Comparaison de chaines
           fiable en YYYY-MM-DD (ordre lexicographique = ordre chronologique). *}
        {assign var='msToday' value=$smarty.now|date_format:"%Y-%m-%d"}
        {assign var='msDateFuture' value=($product.available_date && $product.available_date != '0000-00-00' && $product.available_date > $msToday)}
        {assign var='msCommandable' value=($product.add_to_cart_url && !$msDateFuture)}

        <div class="ms-product__availability ms-product__availability--{$msAvailability}">
          {if $msAvailability == 'available'}
            {* Comportement natif PrestaShop, ne pas personnaliser (docs/SPEC_disponibilite_stock.md §3
               cas 1) : message configure en BO (PS_LABEL_IN_STOCK_PRODUCTS), pas de promesse de delai
               en dur dans le theme — un delai chiffre ("48h") n'est pas garanti pour tout le catalogue. *}
            {if $product.availability_message}
              {$product.availability_message}
            {else}
              {l s='En stock' d='Shop.Theme.Catalog'}
            {/if}
          {elseif $msAvailability == 'last_remaining_items'}
            {l s='Derniers articles en stock' d='Shop.Theme.Catalog'}
          {elseif $msAvailability == 'backorder'}
            {if $product.available_date && $product.available_date != '0000-00-00'}
              {* Date future = bouton bloque (SPEC_disponibilite_stock.md §13, demande
                 client du 04/09). Annoncer « Dispo. le » a cote d'un bouton mort laissait
                 le refus inexplique — signale au COPROJ du 17/09. On nomme desormais la
                 condition d'achat au lieu de promettre une disponibilite. La REGLE est
                 inchangee : seul le libelle bouge. *}
              {if $msDateFuture}
                {l s='Commandable à partir du' d='Shop.Theme.Catalog'} {$product.available_date|date_format:"%d/%m/%Y"}
              {else}
                {l s='Dispo. le' d='Shop.Theme.Catalog'} {$product.available_date|date_format:"%d/%m/%Y"}
              {/if}
            {else}
              {l s='En stock constructeur' d='Shop.Theme.Catalog'}
            {/if}
          {else}
            {l s='Épuisé' d='Shop.Theme.Catalog'}
            {if $product.available_date && $product.available_date != '0000-00-00'}
              — {l s='réassort prévu le' d='Shop.Theme.Catalog'} {$product.available_date|date_format:"%d/%m/%Y"}
            {/if}
          {/if}
        </div>
      </div>

      <div class="product-actions js-product-actions">
        {block name='product_buy'}
          <form action="{$urls.pages.cart}" method="post" id="add-to-cart-or-refresh">
            <input type="hidden" name="token" value="{$static_token}">
            <input type="hidden" name="id_product" value="{$product.id}" id="product_page_product_id">
            <input type="hidden" name="id_customization" value="{$product.id_customization}" id="product_customization_id" class="js-product-customization-id">

            {block name='product_variants'}
              {include file='catalog/_partials/product-variants.tpl'}
            {/block}

            {block name='product_prices'}
              {include file='catalog/_partials/product-prices.tpl'}
            {/block}

            <div class="ms-product__accordion js-accordion">
              <button type="button" class="ms-product__accordion-trigger js-accordion-trigger" aria-expanded="false">
                {l s='Informations de livraison' d='Shop.Theme.Catalog'}
                <span class="ms-product__accordion-icon ms-product__accordion-icon--plus" aria-hidden="true">
                  <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">
                    <path d="M12 5V19" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M5 12H19" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                  </svg>
                </span>
                <span class="ms-product__accordion-icon ms-product__accordion-icon--minus" aria-hidden="true" hidden>
                  <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">
                    <path d="M19 11H5C4.73478 11 4.48043 11.1054 4.29289 11.2929C4.10536 11.4804 4 11.7348 4 12C4 12.2652 4.10536 12.5196 4.29289 12.7071C4.48043 12.8946 4.73478 13 5 13H19C19.2652 13 19.5196 12.8946 19.7071 12.7071C19.8946 12.5196 20 12.2652 20 12C20 11.7348 19.8946 11.4804 19.7071 11.2929C19.5196 11.1054 19.2652 11 19 11Z" fill="black"/>
                  </svg>
                </span>
              </button>
              <div class="ms-product__accordion-body" hidden>
                <div class="ms-product__delivery-rows">
                  <div class="ms-product__delivery-row">
                    <div class="ms-product__delivery-row-left">
                      <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true">
                        <path d="M2.25 6.75H15.75M2.25 6.75V14.25C2.25 14.6642 2.58579 15 3 15H15C15.4142 15 15.75 14.6642 15.75 14.25V6.75M2.25 6.75L3.75 3H14.25L15.75 6.75M7.5 15V10.5H10.5V15" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                      </svg>
                      <span>{l s='Retrait en magasin' d='Shop.Theme.Catalog'}</span>
                    </div>
                    <span class="ms-product__delivery-row-time">{l s='24H' d='Shop.Theme.Catalog'}</span>
                  </div>
                  <div class="ms-product__delivery-row">
                    <div class="ms-product__delivery-row-left">
                      <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true">
                        <path d="M1.5 3.75H12V11.25H1.5V3.75Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M12 6H14.625L16.5 8.625V11.25H12V6Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M4.125 13.875C4.95343 13.875 5.625 13.2034 5.625 12.375C5.625 11.5466 4.95343 10.875 4.125 10.875C3.29657 10.875 2.625 11.5466 2.625 12.375C2.625 13.2034 3.29657 13.875 4.125 13.875Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M13.875 13.875C14.7034 13.875 15.375 13.2034 15.375 12.375C15.375 11.5466 14.7034 10.875 13.875 10.875C13.0466 10.875 12.375 11.5466 12.375 12.375C12.375 13.2034 13.0466 13.875 13.875 13.875Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                      </svg>
                      <span>{l s='Livraison à domicile' d='Shop.Theme.Catalog'}</span>
                    </div>
                    <span class="ms-product__delivery-row-time">{l s='3 À 5 JOURS OUVRÉS' d='Shop.Theme.Catalog'}</span>
                  </div>
                  <div class="ms-product__delivery-row">
                    <div class="ms-product__delivery-row-left">
                      <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 18 18" fill="none" aria-hidden="true">
                        <path d="M1.5 3.75H12V11.25H1.5V3.75Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M12 6H14.625L16.5 8.625V11.25H12V6Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M4.125 13.875C4.95343 13.875 5.625 13.2034 5.625 12.375C5.625 11.5466 4.95343 10.875 4.125 10.875C3.29657 10.875 2.625 11.5466 2.625 12.375C2.625 13.2034 3.29657 13.875 4.125 13.875Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M13.875 13.875C14.7034 13.875 15.375 13.2034 15.375 12.375C15.375 11.5466 14.7034 10.875 13.875 10.875C13.0466 10.875 12.375 11.5466 12.375 12.375C12.375 13.2034 13.0466 13.875 13.875 13.875Z" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        <path d="M7.5 5.25L9 6.75L11.25 4.5" stroke="#484848" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                      </svg>
                      <span>{l s='Livraison en point relais' d='Shop.Theme.Catalog'}</span>
                    </div>
                    <span class="ms-product__delivery-row-time">{l s='3 À 5 JOURS OUVRÉS' d='Shop.Theme.Catalog'}</span>
                  </div>
                </div>
              </div>
            </div>

            {block name='product_add_to_cart'}
              {include file='catalog/_partials/product-add-to-cart.tpl' msCommandable=$msCommandable}
            {/block}

            {* Bloc « cette référence est remplacée » (module megaservice_replacement).
               Placé juste sous l'achat : c'est là que le client agit, et l'achat
               est précisément neutralisé sur une référence remplacée.

               Appel RESTREINT à ce module via `mod=` : le partial standard
               catalog/_partials/product-additional-info.tpl n'était inclus que
               par le quickview, donc ce hook n'a jamais été rendu sur la fiche.
               L'ouvrir sans filtre ferait surgir d'un coup le contenu de tous
               les autres modules qui y sont greffés. Retirer `mod=` pour rouvrir
               le point d'extension à tous. *}
            {block name='product_additional_info'}
              {hook h='displayProductAdditionalInfo' product=$product mod='megaservice_replacement'}
            {/block}

            {block name='product_refresh'}{/block}
          </form>
        {/block}
      </div>

    </div>
  </div>
  </div>

  {* ── Onglets ── *}
  {block name='product_tabs'}
    <div class="ms-container">
    <div class="ms-product__tabs-section">

      <nav class="ms-product__tabs-nav">
        {* La Description est l'onglet ouvert par défaut. Elle n'existe pas
           toujours : sans elle, c'est la Fiche technique qui prend le relais,
           sinon la page s'ouvrirait sur deux onglets fermés. *}
        {if $product.description}
          <button class="ms-product__tab-btn js-product-tab-btn is-active" data-tab="description">{l s='Description' d='Shop.Theme.Catalog'}</button>
        {/if}
        <button class="ms-product__tab-btn js-product-tab-btn{if !$product.description} is-active{/if}" data-tab="features">{l s='Fiche technique' d='Shop.Theme.Catalog'}</button>
        {* Documents joints : notices de montage importées via ba_importer (pièces jointes PrestaShop).
           L'onglet n'existe que si le produit a au moins un document. *}
        {if !empty($product.attachments)}
          <button class="ms-product__tab-btn js-product-tab-btn" data-tab="attachments">{l s='Documents joints' d='Shop.Theme.Catalog'}</button>
        {/if}
        {foreach from=$product.extra_tabs item=extra_tab}
          <button class="ms-product__tab-btn js-product-tab-btn" data-tab="{$extra_tab.id_tab|escape:'htmlall'}">{$extra_tab.title}</button>
        {/foreach}
      </nav>

      <div class="ms-product__tabs-content">

        {if $product.description}
          <div class="ms-product__tab-panel js-product-tab-panel is-active" data-panel="description">
            <div class="ms-product__description">{$product.description nofilter}</div>
          </div>
        {/if}

        <div class="ms-product__tab-panel js-product-tab-panel{if !$product.description} is-active{/if}" data-panel="features">
          {if $product.features}
            <div class="ms-product__features">
              <table class="ms-product__feature-group is-active">
                {* Une caractéristique n'est affichée qu'une fois par couple nom/valeur :
                   l'import en recréait des copies à chaque passage (REC-18). *}
                {assign var='_seen_features' value=[]}
                {foreach from=$product.features item=f}
                  {assign var='_feature_key' value=$f.name|cat:'|'|cat:$f.value}
                  {if !isset($_seen_features[$_feature_key])}
                    {$_seen_features[$_feature_key] = true}
                    <tr>
                      <td class="ms-product__feature-name">{$f.name}</td>
                      <td class="ms-product__feature-value">{$f.value|escape:'htmlall'|nl2br nofilter}</td>
                    </tr>
                  {/if}
                {/foreach}
              </table>
            </div>
          {else}
            {* Pas de caractéristique : on le dit. Le repli sur product-details.tpl
               faisait apparaître « En stock » et la référence dans la fiche
               technique, déjà affichés dans le bloc d'achat (REC-24). *}
            <p class="ms-product__no-features">{l s='Aucune caractéristique technique renseignée pour ce produit.' d='Shop.Theme.Catalog'}</p>
          {/if}
        </div>

        {if !empty($product.attachments)}
          <div class="ms-product__tab-panel js-product-tab-panel" data-panel="attachments">
            <ul class="ms-product__attachments">
              {foreach from=$product.attachments item=attachment}
                <li class="ms-product__attachment">
                  <a class="ms-product__attachment-link" href="{url entity='attachment' params=['id_attachment' => $attachment.id_attachment]}" target="_blank" rel="noopener">
                    <span class="ms-product__attachment-name">{$attachment.name|escape:'htmlall':'UTF-8'}</span>
                    <span class="ms-product__attachment-meta">PDF{if $attachment.file_size_formatted} · {$attachment.file_size_formatted|escape:'htmlall':'UTF-8'}{/if}</span>
                  </a>
                  {if $attachment.description}
                    <p class="ms-product__attachment-desc">{$attachment.description|escape:'htmlall':'UTF-8'}</p>
                  {/if}
                </li>
              {/foreach}
            </ul>
          </div>
        {/if}

        {foreach from=$product.extra_tabs item=extra_tab}
          <div class="ms-product__tab-panel js-product-tab-panel" data-panel="{$extra_tab.id_tab|escape:'htmlall'}">
            {$extra_tab.content nofilter}
          </div>
        {/foreach}

      </div>
    </div>
    </div>
  {/block}

  {* ── Tabs Powerparts (obligatoires / exclues / recommandées / rechange) ── *}
  {* Affiché uniquement pour les produits dans la sous-arborescence Accessoires Powerparts *}
  {if isset($ms_show_powerparts_tabs) && $ms_show_powerparts_tabs}
    {include file='catalog/_partials/product-related-tabs.tpl'}
  {/if}

  {* ── Produits qui pourraient vous plaire ── *}
  {* Utilise $accessories si linkés en BO, sinon fake data (cf. controller override) *}
  {block name='product_accessories'}
    {if isset($ms_suggested_products) && $ms_suggested_products|count > 0}
      <section class="ms-products-section">
        <div class="ms-container">
          <div class="ms-products-section__header">
            <h2 class="ms-products-section__title">{l s='Produits qui pourraient vous plaire' d='Shop.Theme.Catalog'}</h2>
          </div>
          <div class="products">
            {foreach from=$ms_suggested_products item="product_accessory" key="position"}
              {include file='catalog/_partials/miniatures/product.tpl' product=$product_accessory position=$position productClasses="ms-product-card--related"}
            {/foreach}
          </div>
        </div>
      </section>
    {/if}
  {/block}

  {block name='product_footer'}
    {* Bloc « Motos compatibles » (module megaservice_mountability). Appel
       restreint via mod= : ce hook n'était pas rendu par le thème, l'ouvrir
       sans filtre ferait surgir le contenu footer d'autres modules. *}
    {hook h='displayFooterProduct' product=$product mod='megaservice_mountability'}
  {/block}

  {block name='product_images_modal'}
    {include file='catalog/_partials/product-images-modal.tpl'}
  {/block}

</div>
{/block}
