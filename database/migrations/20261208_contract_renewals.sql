ALTER TABLE contracts
    ADD COLUMN renews_contract_id BIGINT UNSIGNED NULL,
    ADD UNIQUE KEY uq_contracts_renews_contract_id (renews_contract_id),
    ADD CONSTRAINT fk_contracts_renews_contract_id
        FOREIGN KEY (renews_contract_id) REFERENCES contracts(id) ON DELETE SET NULL;
