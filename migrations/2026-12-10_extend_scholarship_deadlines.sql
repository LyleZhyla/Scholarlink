-- Extend all scholarship application deadlines to the end of March 2027
UPDATE `scholarship`
SET `Deadline` = '2027-03-31'
WHERE `Deadline` < '2027-03-31';
