-- ============================================================================
-- NfePHP
-- Script: 0018_portal_alterar_servicos_ibs_cbs.sql
--
-- Objetivo:
--   Codigos da Reforma Tributaria (NBS, IBS e CBS) nos servicos salvos do
--   portal. A emissao pelo formulario e as notas recorrentes leem daqui.
--
--   Quem define os codigos e o contador. Vazios, a nota sai sem IBS/CBS.
--   O CST nao e guardado: sao os 3 primeiros digitos da classificacao.
--
-- Pode rodar mais de uma vez.
-- Requisito: 0006 aplicado.
-- ============================================================================

BEGIN;

SET search_path TO public;

ALTER TABLE public.portal_servicos ADD COLUMN IF NOT EXISTS codigo_nbs VARCHAR(9);
ALTER TABLE public.portal_servicos ADD COLUMN IF NOT EXISTS ibs_cbs_classificacao_tributaria VARCHAR(6);
ALTER TABLE public.portal_servicos ADD COLUMN IF NOT EXISTS ibs_cbs_codigo_indicador_operacao VARCHAR(6);
ALTER TABLE public.portal_servicos ADD COLUMN IF NOT EXISTS ibs_cbs_consumo_pessoal BOOLEAN;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'portal_servicos_nbs_chk') THEN
        ALTER TABLE public.portal_servicos ADD CONSTRAINT portal_servicos_nbs_chk
            CHECK (codigo_nbs IS NULL OR codigo_nbs ~ '^[0-9]{9}$');
    END IF;

    -- Os dois codigos andam juntos; consumo pessoal so existe com eles.
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'portal_servicos_ibs_cbs_chk') THEN
        ALTER TABLE public.portal_servicos ADD CONSTRAINT portal_servicos_ibs_cbs_chk
            CHECK (
                (ibs_cbs_classificacao_tributaria IS NULL
                    AND ibs_cbs_codigo_indicador_operacao IS NULL
                    AND ibs_cbs_consumo_pessoal IS NULL)
                OR (ibs_cbs_classificacao_tributaria IS NOT NULL
                    AND ibs_cbs_codigo_indicador_operacao IS NOT NULL
                    AND ibs_cbs_classificacao_tributaria ~ '^[0-9]{6}$'
                    AND ibs_cbs_codigo_indicador_operacao ~ '^[0-9]{6}$')
            );
    END IF;
END
$$;

COMMENT ON COLUMN public.portal_servicos.codigo_nbs IS 'NBS (cNBS), 9 digitos. So vai no Padrao Nacional.';
COMMENT ON COLUMN public.portal_servicos.ibs_cbs_classificacao_tributaria IS 'cClassTrib do IBS/CBS, 6 digitos (os 3 primeiros sao o CST). NULL = nota sem IBS/CBS.';
COMMENT ON COLUMN public.portal_servicos.ibs_cbs_codigo_indicador_operacao IS 'cIndOp, 6 digitos (Anexo VII da NFS-e).';
COMMENT ON COLUMN public.portal_servicos.ibs_cbs_consumo_pessoal IS 'indFinal: uso ou consumo pessoal. NULL = nao informar.';

COMMIT;
