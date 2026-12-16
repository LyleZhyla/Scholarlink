-- Official Tarlac Agricultural University (TAU) Program Offerings (AY 2027-2028)
-- Widens program name columns for full official titles with majors, updates IDs 1-19 to full
-- official names with acronyms, adds BSESS + the remaining 5 official majors (IDs 20-25),
-- and synchronizes users.Major with program.ProgramName.

ALTER TABLE `program`
    MODIFY COLUMN `ProgramName` VARCHAR(180) NOT NULL;

ALTER TABLE `users`
    MODIFY COLUMN `Major` VARCHAR(180) DEFAULT NULL;

INSERT INTO `program` (`ProgramID`, `ProgramName`) VALUES
    (1,  'Bachelor of Science in Agriculture (BSA)'),
    (2,  'Bachelor of Animal Science (BAS)'),
    (3,  'Bachelor of Science in Forestry (BSF)'),
    (4,  'Bachelor of Science in Food Technology (BSFT)'),
    (5,  'Bachelor of Arts in Economics (BAEcon)'),
    (6,  'Bachelor of Science in Psychology (BSPsych)'),
    (7,  'Bachelor of Science in Development Communication (BSDC)'),
    (8,  'Bachelor of Science in Business Administration major in Human Resource Management (BSBA-HRM)'),
    (9,  'Bachelor of Science in Entrepreneurship (BSEntrep)'),
    (10, 'Bachelor of Science in Agribusiness (BSAgrib)'),
    (11, 'Bachelor of Science in Tourism Management (BSTM)'),
    (12, 'Bachelor of Elementary Education (BEEd)'),
    (13, 'Bachelor of Secondary Education major in Science (BSEd-Science)'),
    (14, 'Bachelor of Early Childhood Education (BECEd)'),
    (15, 'Bachelor of Technology and Livelihood Education major in Home Economics (BTLEd-HE)'),
    (16, 'Bachelor of Science in Agricultural and Biosystems Engineering (BSABE)'),
    (17, 'Bachelor of Science in Geodetic Engineering (BSGE)'),
    (18, 'Bachelor of Science in Information Technology (BSIT)'),
    (19, 'Doctor of Veterinary Medicine (DVM)'),
    (20, 'Bachelor of Science in Exercise and Sports Sciences (BSESS)'),
    (21, 'Bachelor of Science in Business Administration major in Financial Management (BSBA-FM)'),
    (22, 'Bachelor of Science in Business Administration major in Marketing Management (BSBA-MM)'),
    (23, 'Bachelor of Secondary Education major in Mathematics (BSEd-Math)'),
    (24, 'Bachelor of Technology and Livelihood Education major in Information Communication and Technology (BTLEd-ICT)'),
    (25, 'Bachelor of Technology and Livelihood Education major in Agri-Fishery Arts (BTLEd-AFA)')
ON DUPLICATE KEY UPDATE `ProgramName` = VALUES(`ProgramName`);

-- Keep cached users.Major synchronized with the official program title
UPDATE `users` u
INNER JOIN `program` p ON p.`ProgramID` = u.`ProgramID`
SET u.`Major` = p.`ProgramName`
WHERE u.`ProgramID` IS NOT NULL;
