-- ============================================================================
-- Migration 008 : date du dernier changement de titre d'une planche
--
-- Contexte : le titre français (nom_fr) des planches est appliqué depuis la
-- table versionnée data/titres_fr/ (fichier client de Jérôme, COPROJ du
-- 17/12/2026). Le sitemap doit signaler ce changement (lastmod), mais date_upd
-- ne peut pas servir : c'est la date du dernier import, affichée en BO
-- (« Importé le », MAX(date_upd) par moto) et réécrite à chaque import.
-- date_titre ne sert qu'au lastmod du sitemap (le plus récent des deux).
--
-- Application : scripts/apply_titres_fr.php ajoute la colonne si elle manque
-- (rien à faire à la main). Ce fichier documente le changement de schéma.
-- Non idempotente (ADD COLUMN) si jouée à la main : une seule fois.
-- ============================================================================

ALTER TABLE `ps_ms_microfiche`
  ADD COLUMN `date_titre` DATETIME NULL DEFAULT NULL AFTER `date_upd`;
