-- ============================================================================
-- NfePHP
-- Script: 0019_nfse_alterar_chave_acesso_alfanumerica.sql
--
-- Objetivo:
--   Aceitar a chave de acesso da NFS-e Nacional no formato da versao 1.02
--   (NT 009, item 2.17): continua com 50 posicoes, mas algumas podem ter
--   letras maiusculas. Sem isto, a nota sai na Receita e falha ao ser gravada.
--
--   O formato e o mesmo do esquema oficial (TSChaveNFSe). As chaves antigas,
--   so com numeros, e as da NF-e (44 numeros) continuam aceitas.
--
-- Pode rodar mais de uma vez.
-- Requisito: 0004 aplicado.
-- ============================================================================

BEGIN;

SET search_path TO public;

ALTER TABLE public.nfse_documentos DROP CONSTRAINT IF EXISTS nfse_documentos_chave_chk;
ALTER TABLE public.nfse_documentos
    ADD CONSTRAINT nfse_documentos_chave_chk
        CHECK (chave_acesso IS NULL
            OR chave_acesso ~ '^([0-9]{44}|[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9])$');

COMMENT ON COLUMN public.nfse_documentos.chave_acesso IS 'NFS-e Nacional: 50 posicoes (letras so no formato 1.02). NF-e: 44 digitos.';

COMMIT;
