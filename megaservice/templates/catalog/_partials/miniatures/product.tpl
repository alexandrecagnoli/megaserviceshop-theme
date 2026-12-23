{block name='product_miniature_item'}
<article class="ms-product-card js-product{if !empty($productClasses)} {$productClasses}{/if}" data-id-product="{$product.id_product}" data-id-product-attribute="{$product.id_product_attribute}">

  {* ── Image + overlay ── *}
  <a href="{$product.url}" class="ms-product-card__media">
    {if $product.cover}
      <picture>
        {if !empty($product.cover.bySize.home_default.sources.avif)}<source srcset="{$product.cover.bySize.home_default.sources.avif}" type="image/avif">{/if}
        {if !empty($product.cover.bySize.home_default.sources.webp)}<source srcset="{$product.cover.bySize.home_default.sources.webp}" type="image/webp">{/if}
        <img src="{$product.cover.bySize.home_default.url}" alt="{$product.name|escape:'html':'UTF-8'}" loading="lazy" width="{$product.cover.bySize.home_default.width}" height="{$product.cover.bySize.home_default.height}">
      </picture>
    {else}
      <img src="{$urls.no_picture_image.bySize.home_default.url}" alt="{$product.name|escape:'html':'UTF-8'}" loading="lazy">
    {/if}

    <div class="ms-product-card__overlay">
      <span class="ms-product-card__overlay-btn">{l s='VOIR LA FICHE PRODUIT' d='Shop.Theme.Actions'}</span>
    </div>

    {* Badge % sur TOUTES les promos : PrestaShop ne fournit discount_percentage
       que pour une remise de type pourcentage ; une remise en montant n'avait que
       le prix barré. On le recalcule alors depuis les prix (REC-30). *}
    {if $product.has_discount}
      {if $product.discount_type === 'percentage' && $product.discount_percentage}
        <span class="ms-product-card__badge">{$product.discount_percentage}</span>
      {elseif $product.regular_price_amount > 0 && $product.price_amount < $product.regular_price_amount}
        <span class="ms-product-card__badge">-{((($product.regular_price_amount - $product.price_amount) / $product.regular_price_amount) * 100)|round}%</span>
      {/if}
    {/if}

    {* Badge "Compatible" — affiché seulement si CE produit est dans la liste de
       montabilité de la moto filtrée ($ms_compatible_ids, cf. CategoryController).
       Ne jamais se contenter du contexte : une liste peut perdre le filtre. *}
    {if isset($ms_show_moto_context) && $ms_show_moto_context && isset($ms_compatible_ids[$product.id_product])}
    <span class="ms-product-card__compat" aria-hidden="true">
      {l s='Compatible' d='Shop.Theme.Catalog'}
      <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none">
        <path d="M5 12L10 17L20 7" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
    </span>
    {/if}
  </a>

  {* ── Infos ── *}
  <div class="ms-product-card__body">

    <h2 class="ms-product-card__name">
      <a href="{$product.url}">{$product.name}</a>
    </h2>

    {* show_price masque le prix quand PS refuse la commande (rupture + comportement
       "deny"). $product.price reste calcule independamment de ce flag : on l'affiche
       toujours, l'indisponibilite est deja signalee par le badge ci-dessous. *}
    {if $product.price}
      <div class="ms-product-card__prices">
        <span class="ms-product-card__price">{$product.price}</span>
        {if $product.has_discount}
          <span class="ms-product-card__price--old">{$product.regular_price}</span>
        {/if}
      </div>
    {/if}

    {* Disponibilité : règle unique + libellés communs — cf. catalog/product.tpl. *}
    {if isset($msRule)}
      {assign var='msA' value=$msRule->forPresentedProduct($product)}
      {assign var='msCommandable' value=($product.add_to_cart_url && $msA.orderable)}
      <div class="ms-product-card__availability">
        {include file='_partials/ms-availability.tpl' msA=$msA mode='compact'}
      </div>
    {else}
      {assign var='msCommandable' value=$product.add_to_cart_url}
    {/if}

    {if $msCommandable}
      <form action="{$product.add_to_cart_url}" method="post" class="ms-product-card__add-form">
        <input type="hidden" name="token" value="{$static_token}">
        <input type="hidden" name="id_product" value="{$product.id_product}">
        <input type="hidden" name="qty" value="1">
        <button type="submit" class="ms-product-card__add">{l s='AJOUTER' d='Shop.Theme.Actions'}</button>
      </form>
    {else}
      {* Non commandable (indisponible, non vendu en ligne, ou précommande quand
         l'interrupteur est désactivé) : lien vers
         la fiche produit, PAS un ajout au panier — libelle et style doivent le dire,
         sinon rien ne distingue visuellement ce cas d'un vrai bouton actif. *}
      <a href="{$product.url}" class="ms-product-card__add ms-product-card__add--disabled">{l s='VOIR LE PRODUIT' d='Shop.Theme.Actions'}</a>
    {/if}

  </div>

</article>
{/block}
