/**
 * Database Module for Store Visitor Tracker
 * Supports local XAMPP MySQL database (`wordpress_practice` / `store_visiting`) via mysql2/promise
 * with automatic table migrations and seed data.
 */

const path = require('path');
require('dotenv').config({ path: path.join(__dirname, '.env') });
const mysql = require('mysql2/promise');

let pool = null;
let isConnected = false;
let currentDbName = process.env.DB_NAME || 'store_visiting';

function getDbConfig(dbName) {
  return {
    host: process.env.DB_HOST || '127.0.0.1',
    port: parseInt(process.env.DB_PORT || '3306', 10),
    user: process.env.DB_USER || 'root',
    password: process.env.DB_PASSWORD || '',
    database: dbName || process.env.DB_NAME || 'store_visiting',
    waitForConnections: true,
    connectionLimit: 10,
    queueLimit: 0,
  };
}

async function initDb() {
  const primaryDb = process.env.DB_NAME || 'store_visiting';
  const targetDbs = Array.from(new Set([primaryDb, 'store_visiting', 'wordpress_practice']));
  let lastError = null;

  for (const dbName of targetDbs) {
    const config = getDbConfig(dbName);
    try {
      pool = mysql.createPool(config);
      // Test initial connection and query active database name from MySQL
      const conn = await pool.getConnection();
      const [dbResult] = await conn.query('SELECT DATABASE() AS current_db');
      currentDbName = dbResult[0]?.current_db || config.database;
      console.log(`✅ Connected to MySQL database "${currentDbName}" at ${config.host}:${config.port}`);
      conn.release();

      // Create Tables
      await createTables();

      // Seed Initial Data if empty
      await seedInitialData();

      isConnected = true;
      return { success: true, engine: 'MySQL', database: currentDbName };
    } catch (err) {
      lastError = err;
      if (pool) {
        try { await pool.end(); } catch (e) {}
        pool = null;
      }
    }
  }

  console.warn(`⚠️ MySQL connection failed (${lastError ? lastError.message : 'Unknown'}). Using in-memory fallback.`);
  isConnected = false;
  currentDbName = 'In-Memory Fallback';
  return { success: false, engine: 'In-Memory', error: lastError?.message };
}

async function createTables() {
  if (!pool) return;

  // 1. Stores / Companies Table
  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_stores (
      id INT AUTO_INCREMENT PRIMARY KEY,
      site_url VARCHAR(255) NOT NULL UNIQUE,
      site_name VARCHAR(255) NULL,
      activation_ip VARCHAR(64) NULL,
      status VARCHAR(32) DEFAULT 'Pending',
      company_name VARCHAR(255) NULL,
      physical_address TEXT NULL,
      telephone VARCHAR(64) NULL,
      official_email VARCHAR(128) NULL,
      website VARCHAR(255) NULL,
      linkedin_url VARCHAR(255) NULL,
      twitter_url VARCHAR(255) NULL,
      industry VARCHAR(128) NULL,
      acquisition_channel VARCHAR(128) NULL,
      is_partner_store TINYINT(1) DEFAULT 0,
      store_api_key VARCHAR(128) NULL,
      plan_tier VARCHAR(32) DEFAULT 'free',
      subscription_status VARCHAR(32) DEFAULT 'inactive',
      paypal_subscription_id VARCHAR(128) NULL,
      paypal_plan_id VARCHAR(128) NULL,
      plan_started_at DATETIME NULL,
      plan_expires_at DATETIME NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_ip (activation_ip),
      INDEX idx_status (status),
      INDEX idx_plan_tier (plan_tier)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  // Safe schema migration for existing svt_stores tables
  const storeMigrations = [
    "ALTER TABLE svt_stores ADD COLUMN store_api_key VARCHAR(128) NULL",
    "ALTER TABLE svt_stores ADD COLUMN plan_tier VARCHAR(32) DEFAULT 'free'",
    "ALTER TABLE svt_stores ADD COLUMN subscription_status VARCHAR(32) DEFAULT 'inactive'",
    "ALTER TABLE svt_stores ADD COLUMN paypal_subscription_id VARCHAR(128) NULL",
    "ALTER TABLE svt_stores ADD COLUMN paypal_plan_id VARCHAR(128) NULL",
    "ALTER TABLE svt_stores ADD COLUMN plan_started_at DATETIME NULL",
    "ALTER TABLE svt_stores ADD COLUMN plan_expires_at DATETIME NULL",
    "ALTER TABLE svt_stores ADD COLUMN tracking_id VARCHAR(64) NULL",
    "ALTER TABLE svt_stores ADD COLUMN settings_json LONGTEXT NULL",
    "ALTER TABLE svt_stores ADD COLUMN owner_user_id INT NULL",
  ];
  for (const sql of storeMigrations) {
    try {
      await pool.query(sql);
    } catch (e) {
      // Column already exists (ER_DUP_FIELDNAME); safe to ignore
    }
  }

  // 2. Visitor Page Hits Table
  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_visitor_hits (
      id INT AUTO_INCREMENT PRIMARY KEY,
      target_store VARCHAR(255) NOT NULL,
      visitor_ip VARCHAR(64) NOT NULL,
      visitor_id VARCHAR(128) NOT NULL,
      matched_store_id INT NULL,
      page_url VARCHAR(500) DEFAULT '/',
      referrer VARCHAR(500) DEFAULT 'Direct Navigation',
      screen_res VARCHAR(32) DEFAULT '1920x1080',
      browser VARCHAR(64) DEFAULT 'Chrome',
      duration_seconds INT DEFAULT 60,
      visit_start_at DATETIME NULL,
      visit_end_at DATETIME NULL,
      active_duration_seconds INT NULL,
      tracking_status VARCHAR(32) DEFAULT 'estimated',
      event_uid VARCHAR(128) NULL,
      visited_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      INDEX idx_target_store (target_store),
      INDEX idx_matched_store (matched_store_id),
      INDEX idx_visitor_ip (visitor_ip),
      UNIQUE KEY uniq_event_uid (event_uid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  const hitMigrations = [
    "ALTER TABLE svt_visitor_hits ADD COLUMN visit_start_at DATETIME NULL",
    "ALTER TABLE svt_visitor_hits ADD COLUMN visit_end_at DATETIME NULL",
    "ALTER TABLE svt_visitor_hits ADD COLUMN active_duration_seconds INT NULL",
    "ALTER TABLE svt_visitor_hits ADD COLUMN tracking_status VARCHAR(32) DEFAULT 'estimated'",
    "ALTER TABLE svt_visitor_hits ADD COLUMN event_uid VARCHAR(128) NULL",
    "ALTER TABLE svt_visitor_hits ADD UNIQUE KEY uniq_event_uid (event_uid)",
  ];
  for (const sql of hitMigrations) {
    try {
      await pool.query(sql);
    } catch (e) {}
  }

  // 3. IP Geolocation & ASN Enrichment Cache Table
  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_ip_cache (
      ip_address VARCHAR(64) PRIMARY KEY,
      company_name VARCHAR(255) NULL,
      physical_address TEXT NULL,
      telephone VARCHAR(64) NULL,
      official_email VARCHAR(128) NULL,
      website VARCHAR(255) NULL,
      industry VARCHAR(128) NULL,
      country VARCHAR(64) NULL,
      city VARCHAR(64) NULL,
      source VARCHAR(64) NULL,
      updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  // 4. Users, User-Stores & Merchant Configured Competitor URLs
  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_users (
      id INT AUTO_INCREMENT PRIMARY KEY,
      name VARCHAR(128) NOT NULL,
      email VARCHAR(191) NOT NULL UNIQUE,
      password_hash VARCHAR(255) NOT NULL,
      store_id INT NULL,
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX idx_user_email (email),
      INDEX idx_user_store (store_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_user_stores (
      id INT AUTO_INCREMENT PRIMARY KEY,
      user_id INT NOT NULL,
      store_id INT NOT NULL,
      role VARCHAR(32) DEFAULT 'owner',
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_user_store (user_id, store_id),
      INDEX idx_us_user (user_id),
      INDEX idx_us_store (store_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  await pool.query(`
    CREATE TABLE IF NOT EXISTS svt_merchant_competitors (
      id INT AUTO_INCREMENT PRIMARY KEY,
      store_id INT NOT NULL,
      competitor_url VARCHAR(500) NOT NULL,
      competitor_domain VARCHAR(255) NOT NULL,
      status VARCHAR(32) DEFAULT 'active',
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      UNIQUE KEY uniq_store_competitor (store_id, competitor_domain),
      INDEX idx_mc_store (store_id),
      INDEX idx_mc_domain (competitor_domain)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  `);

  console.log('📦 Verified MySQL tables: `svt_stores`, `svt_visitor_hits`, `svt_ip_cache`.');
}

async function seedInitialData() {
  // Production Mode: Zero mock or dummy data seeded into MySQL.
  // All telemetry and store records are captured organically in real time.
}

function getPool() {
  return pool;
}

function getIsConnected() {
  return isConnected;
}

function getCurrentDbName() {
  return currentDbName;
}

module.exports = {
  initDb,
  getPool,
  getIsConnected,
  getCurrentDbName,
};
