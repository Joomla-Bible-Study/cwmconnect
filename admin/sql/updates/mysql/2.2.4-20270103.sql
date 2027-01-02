-- Where a member's map pin came from: 'street' (the street address),
-- 'rough' (the town only, as for a PO box), 'manual' (typed in by an
-- administrator, which the geocoder leaves alone), or '' (not known).

ALTER TABLE `#__cwmconnect_details` ADD `geo_source` VARCHAR(16) NOT NULL DEFAULT '' AFTER `lng`;
