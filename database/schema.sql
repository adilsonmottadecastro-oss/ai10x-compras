-- AI10x Compras - esquema PostgreSQL
-- Execute uma vez: psql -U usuario -d banco -f database/schema.sql

CREATE TABLE IF NOT EXISTS households (
    id              SERIAL PRIMARY KEY,
    name            VARCHAR(120) NOT NULL,
    invite_code     VARCHAR(12) UNIQUE NOT NULL,
    home_address    TEXT,
    home_lat        DOUBLE PRECISION,
    home_lng        DOUBLE PRECISION,
    radius_km       NUMERIC(5,1) NOT NULL DEFAULT 5,
    wa_group_jid    VARCHAR(80),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS users (
    id              SERIAL PRIMARY KEY,
    household_id    INT REFERENCES households(id) ON DELETE SET NULL,
    name            VARCHAR(120) NOT NULL,
    email           VARCHAR(160) UNIQUE NOT NULL,
    phone           VARCHAR(20),
    password_hash   VARCHAR(255) NOT NULL,
    role            VARCHAR(20) NOT NULL DEFAULT 'membro',
    is_admin        BOOLEAN NOT NULL DEFAULT false,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_users_phone ON users(phone);

CREATE TABLE IF NOT EXISTS auth_tokens (
    token           CHAR(64) PRIMARY KEY,
    user_id         INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    last_used_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Catálogo de produtos: o coração do sistema. Tudo aponta para cá.
CREATE TABLE IF NOT EXISTS categories (
    id              SERIAL PRIMARY KEY,
    slug            VARCHAR(40) UNIQUE NOT NULL,
    name            VARCHAR(80) NOT NULL,
    icon            VARCHAR(8) NOT NULL DEFAULT '🛒',
    healthy_weight  SMALLINT NOT NULL DEFAULT 0  -- -2 pouco saudável ... +2 muito saudável
);

CREATE TABLE IF NOT EXISTS products (
    id              SERIAL PRIMARY KEY,
    gtin            VARCHAR(14) UNIQUE,
    name            VARCHAR(200) NOT NULL,
    norm_name       VARCHAR(200) NOT NULL,
    brand           VARCHAR(80),
    norm_brand      VARCHAR(80),
    category_id     INT REFERENCES categories(id),
    size_value      NUMERIC(10,3),
    size_unit       VARCHAR(4),              -- g, ml, un
    image_url       TEXT,
    nutriscore      CHAR(1),
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_products_norm ON products(norm_name);
CREATE INDEX IF NOT EXISTS idx_products_brand ON products(norm_brand);

-- Como cada mercado/encarte/nota escreve o mesmo produto
CREATE TABLE IF NOT EXISTS product_aliases (
    id              SERIAL PRIMARY KEY,
    product_id      INT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    alias_norm      VARCHAR(220) NOT NULL,
    store_id        INT,
    UNIQUE (alias_norm, store_id)
);

CREATE TABLE IF NOT EXISTS stores (
    id              SERIAL PRIMARY KEY,
    place_id        VARCHAR(120) UNIQUE,
    cnpj            VARCHAR(14) UNIQUE,
    name            VARCHAR(160) NOT NULL,
    address         TEXT,
    lat             DOUBLE PRECISION,
    lng             DOUBLE PRECISION,
    phone           VARCHAR(30),
    website         TEXT,
    flyer_url       TEXT,
    instagram       VARCHAR(120),
    flyer_status    VARCHAR(30) NOT NULL DEFAULT 'pendente',
    flyer_checked_at TIMESTAMPTZ,
    active          BOOLEAN NOT NULL DEFAULT true,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS household_stores (
    household_id    INT NOT NULL REFERENCES households(id) ON DELETE CASCADE,
    store_id        INT NOT NULL REFERENCES stores(id) ON DELETE CASCADE,
    distance_km     NUMERIC(6,2),
    favorite        BOOLEAN NOT NULL DEFAULT false,
    PRIMARY KEY (household_id, store_id)
);

-- Toda observação de preço: nota, encarte ou etiqueta
CREATE TABLE IF NOT EXISTS prices (
    id              BIGSERIAL PRIMARY KEY,
    product_id      INT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    store_id        INT REFERENCES stores(id) ON DELETE SET NULL,
    price           NUMERIC(10,2) NOT NULL,
    source          VARCHAR(12) NOT NULL,      -- nota, encarte, etiqueta
    household_id    INT,
    observed_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    valid_until     DATE,
    flyer_id        INT
);
CREATE INDEX IF NOT EXISTS idx_prices_prod ON prices(product_id, observed_at DESC);
CREATE INDEX IF NOT EXISTS idx_prices_store ON prices(store_id, observed_at DESC);

CREATE TABLE IF NOT EXISTS flyers (
    id              SERIAL PRIMARY KEY,
    store_id        INT NOT NULL REFERENCES stores(id) ON DELETE CASCADE,
    source_url      TEXT NOT NULL,
    content_hash    CHAR(40),
    status          VARCHAR(20) NOT NULL DEFAULT 'novo',
    offers_found    INT NOT NULL DEFAULT 0,
    valid_until     DATE,
    error           TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (store_id, content_hash)
);

CREATE TABLE IF NOT EXISTS flyer_offers (
    id              SERIAL PRIMARY KEY,
    flyer_id        INT NOT NULL REFERENCES flyers(id) ON DELETE CASCADE,
    product_id      INT REFERENCES products(id) ON DELETE SET NULL,
    raw_name        VARCHAR(220) NOT NULL,
    brand           VARCHAR(80),
    size_text       VARCHAR(40),
    price           NUMERIC(10,2) NOT NULL,
    condition_text  VARCHAR(160)
);

CREATE TABLE IF NOT EXISTS shopping_lists (
    id              SERIAL PRIMARY KEY,
    household_id    INT NOT NULL REFERENCES households(id) ON DELETE CASCADE,
    name            VARCHAR(120) NOT NULL DEFAULT 'Lista da semana',
    status          VARCHAR(12) NOT NULL DEFAULT 'aberta',  -- aberta, concluida
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at       TIMESTAMPTZ
);

CREATE TABLE IF NOT EXISTS list_items (
    id              SERIAL PRIMARY KEY,
    list_id         INT NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    product_id      INT REFERENCES products(id) ON DELETE SET NULL,
    text            VARCHAR(200) NOT NULL,
    quantity        NUMERIC(10,3) NOT NULL DEFAULT 1,
    unit            VARCHAR(10) NOT NULL DEFAULT 'un',
    checked         BOOLEAN NOT NULL DEFAULT false,
    source          VARCHAR(12) NOT NULL DEFAULT 'manual',  -- manual, whatsapp, sugestao
    added_by        INT REFERENCES users(id) ON DELETE SET NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS receipts (
    id              SERIAL PRIMARY KEY,
    household_id    INT NOT NULL REFERENCES households(id) ON DELETE CASCADE,
    store_id        INT REFERENCES stores(id) ON DELETE SET NULL,
    access_key      VARCHAR(44) UNIQUE,
    source_url      TEXT,
    total           NUMERIC(10,2) NOT NULL DEFAULT 0,
    discount        NUMERIC(10,2) NOT NULL DEFAULT 0,
    purchased_at    TIMESTAMPTZ NOT NULL,
    created_by      INT REFERENCES users(id) ON DELETE SET NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS receipt_items (
    id              SERIAL PRIMARY KEY,
    receipt_id      INT NOT NULL REFERENCES receipts(id) ON DELETE CASCADE,
    product_id      INT REFERENCES products(id) ON DELETE SET NULL,
    raw_name        VARCHAR(220) NOT NULL,
    code            VARCHAR(20),
    quantity        NUMERIC(10,3) NOT NULL,
    unit            VARCHAR(6),
    unit_price      NUMERIC(10,3) NOT NULL,
    total           NUMERIC(10,2) NOT NULL
);

-- Aprendizado de marca: aceitou ou recusou um similar
CREATE TABLE IF NOT EXISTS brand_feedback (
    id              SERIAL PRIMARY KEY,
    household_id    INT NOT NULL REFERENCES households(id) ON DELETE CASCADE,
    category_id     INT,
    preferred_brand VARCHAR(80),
    offered_brand   VARCHAR(80),
    accepted        BOOLEAN NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS push_subscriptions (
    id              SERIAL PRIMARY KEY,
    user_id         INT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    endpoint        TEXT UNIQUE NOT NULL,
    p256dh          TEXT NOT NULL,
    auth            TEXT NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS alerts_sent (
    household_id    INT NOT NULL,
    product_id      INT NOT NULL,
    price_id        BIGINT NOT NULL,
    sent_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (household_id, price_id)
);

CREATE TABLE IF NOT EXISTS job_log (
    id              SERIAL PRIMARY KEY,
    job             VARCHAR(40) NOT NULL,
    message         TEXT,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

INSERT INTO categories (slug, name, icon, healthy_weight) VALUES
 ('hortifruti','Hortifrúti','🥦',2),
 ('carnes','Carnes e peixes','🥩',1),
 ('laticinios','Laticínios e ovos','🧀',1),
 ('mercearia','Mercearia','🍚',0),
 ('padaria','Padaria','🥖',0),
 ('bebidas','Bebidas','🧃',-1),
 ('alcoolicas','Bebidas alcoólicas','🍺',-2),
 ('doces','Doces e biscoitos','🍫',-2),
 ('congelados','Congelados','🧊',-1),
 ('frios','Frios','🥓',-1),
 ('limpeza','Limpeza','🧽',0),
 ('higiene','Higiene e beleza','🧴',0),
 ('bebe','Bebê','🍼',0),
 ('pet','Pet','🐾',0),
 ('utilidades','Utilidades e papelaria','📎',0),
 ('outros','Outros','🛒',0)
ON CONFLICT (slug) DO NOTHING;

-- Configurações do sistema editáveis pelo app (sobrepõem o .env)
CREATE TABLE IF NOT EXISTS settings (
    key             VARCHAR(60) PRIMARY KEY,
    value           TEXT,
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Grupos/contatos de WhatsApp que mandam encarte (o número do sistema participa do grupo do mercado)
CREATE TABLE IF NOT EXISTS flyer_sources (
    id              SERIAL PRIMARY KEY,
    jid             VARCHAR(80) UNIQUE NOT NULL,     -- grupo (@g.us) ou contato
    name            VARCHAR(160),
    store_id        INT REFERENCES stores(id) ON DELETE SET NULL,
    active          BOOLEAN NOT NULL DEFAULT true,
    last_media_at   TIMESTAMPTZ,
    media_count     INT NOT NULL DEFAULT 0,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
