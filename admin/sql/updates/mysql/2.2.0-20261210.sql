-- The head of each household: Planning Center's primary contact, a person id.
ALTER TABLE `#__cwmconnect_familyunit` ADD `pc_primary_contact_id` BIGINT NULL AFTER `pc_household_id` /** CAN FAIL **/;
