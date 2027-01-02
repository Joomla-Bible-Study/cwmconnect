-- The hide choices a member set themselves, kept aside while the church
-- follows what members share in Church Center, and put back when it stops.
-- NULL while it doesn't.

ALTER TABLE `#__cwmconnect_details` ADD `own_hidden_fields` VARCHAR(255) NULL DEFAULT NULL AFTER `hidden_fields`;
