CREATE TABLE client_task_series (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(191) NOT NULL,
  priority ENUM('low','normal','high') NOT NULL DEFAULT 'normal',
  cadence ENUM('weekly','monthly','quarterly') NOT NULL,
  anchor_day TINYINT UNSIGNED NOT NULL,
  next_date DATE NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  INDEX idx_client_task_series_due (active, next_date),
  CONSTRAINT fk_client_task_series_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
);

ALTER TABLE client_tasks
  ADD COLUMN series_id BIGINT UNSIGNED NULL,
  ADD COLUMN scheduled_for DATE NULL,
  ADD UNIQUE KEY uq_client_tasks_occurrence (series_id, scheduled_for),
  ADD CONSTRAINT fk_client_tasks_series FOREIGN KEY (series_id) REFERENCES client_task_series(id) ON DELETE SET NULL;
