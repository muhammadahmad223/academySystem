CREATE TABLE IF NOT EXISTS teacher_salary_entries (
    id INT NOT NULL AUTO_INCREMENT,
    teacher_id INT NOT NULL,
    account_id INT NOT NULL,
    entry_type ENUM('Salary', 'Advance') NOT NULL,
    salary_month CHAR(7) NULL,
    salary_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    advance_recovered DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    amount DECIMAL(10,2) NOT NULL,
    payment_date DATE NOT NULL,
    ledger_transaction_id INT NULL,
    remarks TEXT NULL,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_teacher_salary_month (teacher_id, entry_type, salary_month),
    KEY idx_teacher_salary_history (teacher_id, payment_date, id),
    KEY idx_teacher_salary_ledger (ledger_transaction_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
