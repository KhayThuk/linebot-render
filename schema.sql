-- Run once in Supabase SQL Editor. No public access.
create table if not exists public.khaythuk_subscriptions (
  record_id text primary key,
  line_user_id text not null,
  line_name text not null default '',
  product_code text not null default '',
  product_name text not null,
  package_label text not null,
  package_group text not null default '',
  price integer not null check (price >= 0),
  duration_days integer check (duration_days > 0),
  started_at timestamptz not null,
  expires_at timestamptz,
  payment_method text not null default '',
  payment_status text not null default 'qr_received_unverified',
  created_at timestamptz not null default now()
);
create index if not exists khaythuk_subscriptions_expiry_idx on public.khaythuk_subscriptions (expires_at);
create index if not exists khaythuk_subscriptions_customer_idx on public.khaythuk_subscriptions (line_user_id);
alter table public.khaythuk_subscriptions enable row level security;
revoke all on public.khaythuk_subscriptions from public, anon, authenticated;
grant select, insert on public.khaythuk_subscriptions to service_role;
