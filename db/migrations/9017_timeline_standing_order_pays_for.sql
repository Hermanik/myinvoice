-- Standing orders: the month a payment is for — fork-private migration, 9xxx range.
--
-- timeline_standing_orders.pays_for   'current'  = the payment of month M pays the obligation for month M (advances
--                                                  paid in the month they are for, e.g. the health advance for
--                                                  January paid on 5 January although it is due on 8 February),
--                                     'previous' = the payment of month M pays the obligation for month M - 1 (the
--                                                  health advance for January paid on 5 February).
--
-- It decides the flat-tax and insurance advances, which are monthly; an income tax advance (quarterly or half-yearly)
-- is still paid by the latest payment before its due date. The existing orders pay for the current month, which is
-- the default.
--
-- Idempotence: ADD COLUMN IF NOT EXISTS only. Re-run safe.

SET NAMES utf8mb4;

ALTER TABLE timeline_standing_orders
  ADD COLUMN IF NOT EXISTS pays_for ENUM('current','previous') NOT NULL DEFAULT 'current'
    COMMENT 'current = a payment pays the obligation for its own month, previous = for the month before' AFTER day_of_month;
