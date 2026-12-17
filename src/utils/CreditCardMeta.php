<?php

namespace VindiPaymentGateways;

use WC_Order;

/**
 * Extração e persistência dos dados de cartão de crédito (bandeira,
 * últimos 4 dígitos e parcelas) usados tanto no checkout
 * (PaymentProcessor) quanto na renovação (Webhooks/WebhooksHelpers).
 *
 * Os dados são espelhados em metas dedicadas do pedido para que
 * integrações externas (ERPs) possam lê-los diretamente, sem precisar
 * desserializar o JSON salvo em `vindi_order`.
 */
class CreditCardMeta
{
    const META_BRAND        = '_vindi_credit_card_brand';
    const META_LAST_FOUR    = '_vindi_credit_card_last_four';
    const META_INSTALLMENTS = '_vindi_credit_card_installments';

    /**
     * Extrai a bandeira do cartão de uma charge da Vindi.
     *
     * Prioriza `payment_company.code` (ex.: "mastercard", "visa"), depois
     * `payment_company.name` e, por fim,
     * `last_transaction.gateway_response_fields.brand`.
     *
     * @param array|object $charge Charge retornada pela API ou pelo webhook.
     *
     * @return string String vazia quando não for possível determinar.
     */
    public static function extract_brand($charge)
    {
        $charge = self::to_array($charge);

        if (!empty($charge['payment_company']['code'])) {
            return (string) $charge['payment_company']['code'];
        }
        if (!empty($charge['payment_company']['name'])) {
            return (string) $charge['payment_company']['name'];
        }
        if (!empty($charge['last_transaction']['gateway_response_fields']['brand'])) {
            return (string) $charge['last_transaction']['gateway_response_fields']['brand'];
        }
        return '';
    }

    /**
     * Extrai os últimos 4 dígitos do cartão de uma charge da Vindi.
     *
     * @param array|object $charge Charge retornada pela API ou pelo webhook.
     *
     * @return string String vazia quando não for possível determinar.
     */
    public static function extract_last_four($charge)
    {
        $charge = self::to_array($charge);
        $fields = $charge['last_transaction']['gateway_response_fields'] ?? array();

        if (!empty($fields['card_number_last_four'])) {
            return (string) $fields['card_number_last_four'];
        }
        if (!empty($fields['card_number'])) {
            $digits = preg_replace('/\D/', '', (string) $fields['card_number']);
            if (strlen($digits) >= 4) {
                return substr($digits, -4);
            }
        }
        return '';
    }

    /**
     * Grava (ou remove) as metas de cartão no pedido a partir da estrutura
     * `vindi_order`.
     *
     * As metas só são gravadas quando o pagamento é por cartão de crédito;
     * caso contrário são removidas para não manter dados de uma tentativa
     * anterior.
     *
     * @param WC_Order  $order           Pedido a ser atualizado (não é salvo aqui).
     * @param array     $order_post_meta Estrutura salva na meta `vindi_order`.
     * @param bool|null $is_credit_card  Força o tipo de pagamento. Quando null,
     *     é detectado pelo `payment_method` das faturas.
     */
    public static function persist(WC_Order $order, array $order_post_meta, $is_credit_card = null)
    {
        $brand        = '';
        $last_four    = '';
        $installments = null;
        $detected     = false;

        foreach ($order_post_meta as $entry) {
            if (!is_array($entry) || !isset($entry['bill']) || !is_array($entry['bill'])) {
                continue;
            }
            $bill = $entry['bill'];
            if (!empty($bill['payment_method']) && 'credit_card' === $bill['payment_method']) {
                $detected = true;
            }
            if ('' === $brand && !empty($bill['brand'])) {
                $brand = (string) $bill['brand'];
            }
            if ('' === $last_four && !empty($bill['card_last_four'])) {
                $last_four = (string) $bill['card_last_four'];
            }
            if (null === $installments && isset($bill['installments'])) {
                $installments = (int) $bill['installments'];
            }
        }

        if (null === $is_credit_card) {
            $is_credit_card = $detected;
        }

        if ($is_credit_card && '' !== $brand) {
            $order->update_meta_data(self::META_BRAND, $brand);
        } else {
            $order->delete_meta_data(self::META_BRAND);
        }

        if ($is_credit_card && '' !== $last_four) {
            $order->update_meta_data(self::META_LAST_FOUR, $last_four);
        } else {
            $order->delete_meta_data(self::META_LAST_FOUR);
        }

        if ($is_credit_card && null !== $installments && $installments > 0) {
            $order->update_meta_data(self::META_INSTALLMENTS, $installments);
        } else {
            $order->delete_meta_data(self::META_INSTALLMENTS);
        }
    }

    /**
     * Normaliza objetos (payload do webhook) para array.
     *
     * @param array|object|null $data
     *
     * @return array
     */
    private static function to_array($data)
    {
        if (is_array($data)) {
            return $data;
        }
        if (is_object($data)) {
            return json_decode(wp_json_encode($data), true) ?: array();
        }
        return array();
    }
}
