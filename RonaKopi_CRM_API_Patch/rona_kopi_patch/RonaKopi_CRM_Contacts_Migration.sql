-- Rona Kopi ERP: CRM + baseline contact seed
-- Target: MariaDB 10.4+ / MySQL 8+
-- Run AFTER importing the core ERP schema and users table.
-- Safe to re-run: CRM tables use stable IDs and contact rows use upsert.

CREATE TABLE IF NOT EXISTS crm_leads (
    lead_id VARCHAR(24) NOT NULL PRIMARY KEY,
    lead_name VARCHAR(200) NOT NULL,
    contact_id VARCHAR(32) NULL,
    expected_revenue DECIMAL(18,2) NOT NULL DEFAULT 0,
    stage VARCHAR(32) NOT NULL DEFAULT 'New',
    assigned_to VARCHAR(64) NULL,
    created_by VARCHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_crm_leads_contact (contact_id),
    KEY idx_crm_leads_stage (stage),
    CONSTRAINT fk_crm_leads_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS crm_opportunities (
    opportunity_id VARCHAR(24) NOT NULL PRIMARY KEY,
    lead_id VARCHAR(24) NOT NULL,
    contact_id VARCHAR(32) NULL,
    expected_revenue DECIMAL(18,2) NOT NULL DEFAULT 0,
    stage VARCHAR(32) NOT NULL DEFAULT 'Qualified',
    created_by VARCHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_crm_opportunity_lead (lead_id),
    KEY idx_crm_opportunity_contact (contact_id),
    CONSTRAINT fk_crm_opp_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(lead_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_crm_opp_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Six customers and four vendors required by the assignment PDF.
INSERT INTO contacts
(id, name, contact_type, city, address, phone, email, credit_limit, payment_terms, tax_id, is_active)
VALUES
('C001','Toko Oleh-Oleh Lancang Kuning','Customer','Pekanbaru',NULL,NULL,NULL,1500000,'NET 14',NULL,1),
('C002','CV Kopi Pelita Riau','Customer','Dumai',NULL,NULL,NULL,3000000,'NET 30',NULL,1),
('C003','Kafe Muara Rasa','Customer','Siak',NULL,NULL,NULL,2000000,'NET 14',NULL,1),
('C004','Minimarket Meranti','Customer','Bengkalis',NULL,NULL,NULL,2500000,'NET 30',NULL,1),
('C005','Warung Pagi Senapelan','Customer','Pekanbaru',NULL,NULL,NULL,800000,'COD',NULL,1),
('C006','PT Ritel Andalas','Customer','Padang',NULL,NULL,NULL,5000000,'NET 30',NULL,1),
('V01','Koperasi Arabika Gayo','Vendor','Aceh Tengah',NULL,NULL,NULL,0,'NET 30',NULL,1),
('V02','CV Robusta Kerinci','Vendor','Kerinci',NULL,NULL,NULL,0,'NET 30',NULL,1),
('V03','PT Kemasan Sumatra','Vendor','Medan',NULL,NULL,NULL,0,'NET 14',NULL,1),
('V04','CV Distribusi Mitra','Vendor','Pekanbaru',NULL,NULL,NULL,0,'NET 14',NULL,1)
ON DUPLICATE KEY UPDATE
    name=VALUES(name),
    contact_type=VALUES(contact_type),
    city=VALUES(city),
    credit_limit=VALUES(credit_limit),
    payment_terms=VALUES(payment_terms),
    is_active=1;

-- Seed LEAD-0001 as specified in the PDF; tie it to customer C001 and Sales user Dina.
INSERT INTO crm_leads
(lead_id, lead_name, contact_id, expected_revenue, stage, assigned_to, created_by)
SELECT 'LEAD-0001', 'Toko Oleh-Oleh Lancang Kuning', 'C001', 444000, 'Open', u.id, u.id
FROM users u
WHERE u.role = 'Sales' AND u.name = 'Dina Putri'
LIMIT 1
ON DUPLICATE KEY UPDATE
    lead_name=VALUES(lead_name),
    contact_id=VALUES(contact_id),
    expected_revenue=VALUES(expected_revenue),
    stage=IF(stage IN ('Converted','Qualified'), stage, VALUES(stage)),
    assigned_to=COALESCE(assigned_to, VALUES(assigned_to));
