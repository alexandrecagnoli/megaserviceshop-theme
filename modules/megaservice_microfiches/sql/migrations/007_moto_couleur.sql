-- ============================================================================
-- Migration 007 : une ligne par modele ET par couleur (ps_ms_moto.couleur)
--
-- Contexte : l'import dedupliquait par `modelnumber` seul, donc une moto livree
-- en deux couleurs (ex. 1290 Super Duke R 2023 : noire F9903W2, orange F9903W9)
-- n'avait qu'UNE ligne, nommee d'apres la premiere couleur du fichier. L'autre
-- couleur etait invisible dans le selecteur, et le VIN d'une moto orange
-- renvoyait « noire ». La couleur entre dans la cle naturelle.
--
-- Les lignes existantes gardent leur id_moto : elles prennent la couleur de leur
-- serial retenu lors du prochain import (scripts/cli/import_motos.php), qui
-- « reclame » la ligne historique (couleur vide) de chaque modele avant d'en
-- creer une par couleur supplementaire.
--
-- ORDRE : appliquer cette migration AVANT le reimport des CSV motos.
-- Application : phpMyAdmin (Plesk > Bases > megaserviceshop > SQL), prefixe ps_.
-- Non idempotente (ADD COLUMN) : a jouer une seule fois.
-- ============================================================================

ALTER TABLE `ps_ms_moto`
  ADD COLUMN `couleur` VARCHAR(32) NOT NULL DEFAULT '' AFTER `marque`,
  DROP INDEX `uk_modelnumber`,
  ADD UNIQUE KEY `uk_modelnumber_couleur` (`modelnumber`, `couleur`);
