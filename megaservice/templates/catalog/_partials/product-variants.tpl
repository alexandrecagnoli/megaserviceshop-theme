{**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License 3.0 (AFL-3.0)
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to https://devdocs.prestashop.com/ for more information.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 *}
{* TOUTES les variantes en menu déroulant (demande Alex) : quel que soit le type
   de groupe (select / radio / color), on affiche un <select> unique. On garde le
   design « liste déroulante » du thème (ms-product__qty-*) et les attributs
   data-product-attribute / name=group[...] attendus par product.js natif.

   Disponibilité par option : sur un produit à UN SEUL groupe, chaque option = une
   déclinaison → on suffixe le libellé avec la dispo (cf. ms_variant_availability,
   calculé dans override ProductController). Multi-groupes → pas de suffixe (map vide). *}
<div class="product-variants js-product-variants">
  {foreach from=$groups key=id_attribute_group item=group}
    {if !empty($group.attributes)}
    <div class="clearfix product-variants-item product-variants-item--select">
      {if $group.attributes|count <= 1}
        {* Valeur unique : pas de choix réel → input caché (la déclinaison reste
           dans le formulaire), pas de menu à une seule option. *}
        {foreach from=$group.attributes key=id_attribute item=group_attribute}
          <input type="hidden" data-product-attribute="{$id_attribute_group}" name="group[{$id_attribute_group}]" value="{$id_attribute}">
        {/foreach}
      {else}
        <div class="ms-product__qty-row">
          <label class="ms-product__qty-label" for="group_{$id_attribute_group}">{$group.name}</label>
          <div class="ms-product__qty-control ms-product__qty-control--variant">
            <select
              class="form-control form-control-select ms-product__qty-select"
              id="group_{$id_attribute_group}"
              aria-label="{$group.name}"
              data-product-attribute="{$id_attribute_group}"
              name="group[{$id_attribute_group}]">
              {foreach from=$group.attributes key=id_attribute item=group_attribute}
                <option value="{$id_attribute}" title="{$group_attribute.name}"{if $group_attribute.selected} selected="selected"{/if}>{$group_attribute.name}{if isset($ms_variant_availability) && isset($ms_variant_availability[$id_attribute])} — {$ms_variant_availability[$id_attribute].label}{/if}</option>
              {/foreach}
            </select>
            <svg class="ms-product__qty-chevron" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
              <path d="M4 6L8 10L12 6" stroke="#000" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
          </div>
        </div>
      {/if}
    </div>
    {/if}
  {/foreach}
</div>
