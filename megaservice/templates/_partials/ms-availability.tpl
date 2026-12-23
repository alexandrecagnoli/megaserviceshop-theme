{**
 * Disponibilité — SEUL endroit où s'écrivent les libellés et les délais.
 * Fiche produit, cartes de listing, panier, tunnel et planches de microfiches
 * incluent ce gabarit avec le résultat de MsAvailabilityRule (module
 * megaservice_availability) : mêmes états, mêmes mots partout.
 *
 * Paramètres :
 *   msA   résultat de $msRule->forPresentedProduct() / forProducts()
 *   mode  full (fiche) | compact (carte, planche) | line (panier, tunnel)
 *
 * Libellés PROVISOIRES (24/12/2026) : le wording définitif est fourni par Alex.
 *}
{if isset($msA) && $msA}
  {assign var='msMode' value=$mode|default:'full'}
  <div class="ms-avail ms-avail--{$msA.state} ms-avail--{$msMode}" data-ms-avail="{$msA.state}">
    {if $msA.state == 'immediate'}
      <span class="ms-avail__label">{l s='En stock' d='Shop.Theme.Catalog'}</span>
      <span class="ms-avail__delay">{l s='Expédié sous 48 h' d='Shop.Theme.Catalog'}</span>
    {elseif $msA.state == 'on_order'}
      <span class="ms-avail__label">{l s='En stock constructeur' d='Shop.Theme.Catalog'}</span>
      <span class="ms-avail__delay">{l s='Expédié sous 5 à 7 jours' d='Shop.Theme.Catalog'}</span>
    {elseif $msA.state == 'preorder'}
      <span class="ms-avail__label">{l s='Précommande' d='Shop.Theme.Catalog'}</span>
      <span class="ms-avail__delay">{l s='Expédition estimée entre le %from% et le %to%' sprintf=['%from%' => $msA.date_from|date_format:'%d/%m/%Y', '%to%' => $msA.date_to|date_format:'%d/%m/%Y'] d='Shop.Theme.Catalog'}</span>
    {elseif $msA.state == 'not_sellable'}
      {if $msA.reason == 'offline'}
        <span class="ms-avail__label">{l s='Non vendu en ligne' d='Shop.Theme.Catalog'}</span>
        <span class="ms-avail__delay">{l s='Disponible en concession' d='Shop.Theme.Catalog'}</span>
      {else}
        <span class="ms-avail__label">{l s='Non disponible' d='Shop.Theme.Catalog'}</span>
      {/if}
    {else}
      <span class="ms-avail__label">{l s='Indisponible' d='Shop.Theme.Catalog'}</span>
      {if $msA.date}
        <span class="ms-avail__delay">{l s='Retour prévu le %date%' sprintf=['%date%' => $msA.date|date_format:'%d/%m/%Y'] d='Shop.Theme.Catalog'}</span>
      {/if}
    {/if}
    {if $msMode == 'line' && $msA.partial_immediate > 0 && ($msA.state == 'on_order' || $msA.state == 'preorder')}
      <span class="ms-avail__partial">{l s='dont %n% en stock magasin, expédié(s) sous 48 h' sprintf=['%n%' => $msA.partial_immediate] d='Shop.Theme.Catalog'}</span>
    {/if}
  </div>
{/if}
