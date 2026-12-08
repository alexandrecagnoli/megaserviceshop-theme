-- ============================================================================
-- Seed du dictionnaire maître (partie, numero) -> nom FR des catégories de
-- microfiches (ms_microfiche_label). Issu du glossaire EN->FR (ticket REC-90).
--
-- L'import (MicrofichesImporter::referenceLabel) lit cette table à la création
-- d'une catégorie : une catégorie dont le numéro est connu naît en français
-- plutôt qu'en placeholder « TODO_ ». À (re)charger après un nouvel environnement
-- ou pour pousser une mise à jour du dictionnaire.
--
-- Remplacer PREFIX_ par le préfixe de tables (ps_), puis exécuter.
-- Idempotent (ON DUPLICATE KEY UPDATE).
-- ============================================================================
INSERT INTO `PREFIX_ms_microfiche_label` (`partie`,`numero_constructeur`,`nom_fr`) VALUES
('cycle',1,'Fourche avant'),
('cycle',2,'Guidon'),
('cycle',3,'Cadre'),
('cycle',4,'Suspension arrière'),
('cycle',5,'Échappement'),
('cycle',6,'Filtre à air'),
('cycle',7,'Réservoir et selle'),
('cycle',8,'Carénage'),
('cycle',9,'Roue avant'),
('cycle',10,'Roue arrière'),
('cycle',11,'Faisceau électrique'),
('cycle',12,'Accessoires'),
('cycle',13,'Freinage'),
('cycle',14,'Éclairage et instruments'),
('cycle',15,'Filtre à charbon actif'),
('cycle',19,'Outils spéciaux'),
('cycle',20,'Pack accessoires'),
('cycle',27,'Nouvelles pièces'),
('cycle',29,'Outils de diagnostic'),
('cycle',30,'Carter moteur'),
('cycle',31,'Système d''air secondaire'),
('cycle',32,'Embrayage'),
('cycle',35,'Refroidissement'),
('cycle',40,'Démarreur électrique'),
('cycle',42,'ABS et aide à la conduite'),
('cycle',61,'Train avant'),
('cycle',80,'Étiquette informations techniques'),
('cycle',90,'Cales de réglage'),
('cycle',91,'Autres'),
('moteur',4,'Amortisseur'),
('moteur',5,'Échappement'),
('moteur',27,'Nouvelles pièces'),
('moteur',29,'Outils de diagnostic'),
('moteur',30,'Carter moteur'),
('moteur',31,'Carburateur et air secondaire'),
('moteur',32,'Embrayage'),
('moteur',33,'Boîte de vitesses'),
('moteur',34,'Sélecteur de vitesses'),
('moteur',35,'Refroidissement'),
('moteur',36,'Culasse et distribution'),
('moteur',37,'Commande d''échappement'),
('moteur',38,'Lubrification'),
('moteur',39,'Allumage'),
('moteur',40,'Démarreur électrique'),
('moteur',41,'Boîtier d''injection'),
('moteur',45,'Chargeur et convertisseur DC/DC'),
('moteur',47,'Moteur électrique, MDU et VCU'),
('moteur',91,'Autres')
ON DUPLICATE KEY UPDATE `nom_fr` = VALUES(`nom_fr`);
