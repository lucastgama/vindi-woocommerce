<?php

namespace VindiPaymentGateways;

use WC_Customer;

class CustomerController
{

  /**
   * @var VindiSettings
   */
  private $vindi_settings;

  /**
   * @var VindiRoutes
   */
  private $routes;

  function __construct(VindiSettings $vindi_settings)
  {

    $this->vindi_settings = $vindi_settings;
    $this->routes = $vindi_settings->routes;

    // Fires immediately after a new user is registered.
    add_action('user_register', array($this, 'create'), 10, 1);

    // Fires immediately after an existing user is updated.
    add_action('woocommerce_customer_save_address', array($this, 'update'), 10, 1);
    add_action('woocommerce_save_account_details', array($this, 'update'), 10, 1);
    add_action('delete_user', array($this, 'delete'), 10, 1);
  }

  /**
   * When a new user is created within the WP, it is reflected in the Vindi.
   *
   * @since 1.0.0
   * @version 1.0.0
   */
  function create($user_id, $order = null)
  {
    $customer = new WC_Customer($user_id);

    $createdUser = $this->routes->createCustomer(
      $this->build_customer_payload($customer, $order)
    );

    if (isset($createdUser['id']) && $createdUser['id']) {
      update_user_meta($user_id, 'vindi_customer_id', $createdUser['id']);
    }

    return $createdUser;
  }


  /**
   * When a user is updated within the WP, it is reflected in the Vindi.
   *
   * Called from checkout (with the order) and from "Minha conta" hooks
   * (woocommerce_save_account_details / woocommerce_customer_save_address),
   * where there is no order.
   *
   * @since 1.0.0
   * @version 1.0.0
   */

  function update($user_id, $order = null)
  {
    $vindi_customer_id = get_user_meta($user_id, 'vindi_customer_id', true);

    if (!empty($vindi_customer_id)) {
      $vindiUser = $this->routes->findCustomerById($vindi_customer_id);
    }
    if (empty($vindi_customer_id) || empty($vindiUser)) {
      $vindiUser = $this->routes->findCustomerByCode($user_id);
      if (!empty($vindiUser['id'])) {
        $vindi_customer_id = $vindiUser['id'];
        update_user_meta($user_id, 'vindi_customer_id', $vindi_customer_id);
      }
    }

    if (empty($vindi_customer_id) || empty($vindiUser)) {
      $user = get_user_by('id', $user_id);
      if ($user) {
        $email = $user->user_email;
        $vindiUser = $this->routes->findCustomerByEmail($email);
        if (!empty($vindiUser['id'])) {
          $vindi_customer_id = $vindiUser['id'];
          update_user_meta($user_id, 'vindi_customer_id', $vindi_customer_id);
        }
      }
    }

    if (empty($vindi_customer_id)) {
      return $this->create($user_id, $order);
    }
    if (!$vindiUser) {
      return $this->create($user_id, $order);
    }

    $customer = new WC_Customer($user_id);
    $payload = $this->build_customer_payload($customer, $order, $vindiUser['phones'] ?? []);

    // Nothing changed: avoid a needless PUT (and any chance of overwriting data).
    if (!$this->has_changes($payload, $vindiUser)) {
      return $vindiUser;
    }

    return $this->routes->updateCustomer($vindi_customer_id, $payload);
  }

  /**
   * Build the customer body sent to Vindi.
   *
   * `registry_code`, `notes` and `metadata` are only sent when they have a
   * value: Vindi replaces the stored value with whatever is sent, so an
   * empty string would erase the customer's CPF/CNPJ.
   *
   * @param WC_Customer   $customer
   * @param WC_Order|null $order
   * @param array         $vindi_phones Phones the customer already has in Vindi.
   *
   * @return array
   */
  private function build_customer_payload($customer, $order = null, $vindi_phones = [])
  {
    $user = $customer->get_data();
    $name = (!$user['first_name']) ? $user['display_name'] : $user['first_name'] . ' ' . $user['last_name'];

    $document = $this->get_document_data($customer, $order);
    if (!empty($document['name'])) {
      $name = $document['name'];
    }

    $payload = array(
      'name' => $name,
      'email' => ($user['email']) ? $user['email'] : '',
      'code' => 'WC-USER-' . $user['id'],
      'address' => array(
        'street' => ($customer->get_billing_address_1()) ? $customer->get_billing_address_1() : '',
        'number' => ($customer->get_meta('billing_number')) ? $customer->get_meta('billing_number') : '',
        'additional_details' => ($customer->get_billing_address_2()) ?  $customer->get_billing_address_2() : '',
        'zipcode' => ($customer->get_billing_postcode()) ? $customer->get_billing_postcode() : '',
        'neighborhood' => ($customer->get_meta('billing_neighborhood')) ? $customer->get_meta('billing_neighborhood') : '',
        'city' => ($customer->get_billing_city()) ? $customer->get_billing_city() : '',
        'state' => ($customer->get_billing_state()) ? $customer->get_billing_state() : '',
        'country' => ($customer->get_billing_country()) ? $customer->get_billing_country() : ''
      ),
      'phones' => $this->build_phones($customer, $vindi_phones),
    );

    if (!empty($document['registry_code'])) {
      $payload['registry_code'] = $document['registry_code'];
    }
    if (!empty($document['notes'])) {
      $payload['notes'] = $document['notes'];
    }
    if (!empty($document['metadata'])) {
      $payload['metadata'] = $document['metadata'];
    }

    return $payload;
  }

  /**
   * CPF/CNPJ and related data. Read from the order when there is one,
   * falling back to what is saved in the customer's account (billing fields
   * of Brazilian Market on WooCommerce), so saving "Minha conta" keeps it.
   *
   * @param WC_Customer   $customer
   * @param WC_Order|null $order
   *
   * @return array{name: string, registry_code: string, notes: string, metadata: array}
   */
  private function get_document_data($customer, $order = null)
  {
    $has_order = $order && method_exists($order, 'needs_payment');

    $get = function ($key) use ($customer, $order, $has_order) {
      $value = $has_order ? $order->get_meta('_' . $key) : '';
      if ('' === trim((string) $value)) {
        $value = $customer->get_meta($key);
      }
      return trim((string) $value);
    };

    $first_name = $has_order && $order->get_billing_first_name() ? $order->get_billing_first_name() : $customer->get_billing_first_name();
    $last_name = $has_order && $order->get_billing_last_name() ? $order->get_billing_last_name() : $customer->get_billing_last_name();
    $company = $has_order && $order->get_billing_company() ? $order->get_billing_company() : $customer->get_billing_company();

    $cpf = $get('billing_cpf');
    $cnpj = $get('billing_cnpj');
    $person_type = $get('billing_persontype');
    $is_company = '2' === $person_type || ('' === $person_type && '' === $cpf && '' !== $cnpj);
    $send_nfe = $this->vindi_settings->send_nfe_information();

    $data = array(
      'name' => '',
      'registry_code' => '',
      'notes' => '',
      'metadata' => array(),
    );

    if ($is_company) {
      $data['name'] = (string) $company;
      $data['registry_code'] = $cnpj;
      $full_name = trim($first_name . ' ' . $last_name);
      if ('' !== $full_name) {
        $data['notes'] = sprintf('Nome: %s', $full_name);
      }
      if ($send_nfe && '' !== ($ie = $get('billing_ie'))) {
        $data['metadata']['inscricao_estadual'] = $ie;
      }
    } else {
      $data['registry_code'] = $cpf;
      if ($send_nfe && '' !== ($rg = $get('billing_rg'))) {
        $data['metadata']['carteira_de_identidade'] = $rg;
      }
    }

    return $data;
  }

  /**
   * Whether the payload differs from what Vindi already has.
   * Conservative: anything it can't match counts as a change.
   *
   * @param array $payload
   * @param array $vindi_user
   *
   * @return bool
   */
  private function has_changes($payload, $vindi_user)
  {
    $digits = function ($value) {
      return preg_replace('/\D+/', '', (string) $value);
    };
    $text = function ($value) {
      return trim((string) $value);
    };

    if ($text($payload['name']) !== $text($vindi_user['name'] ?? '')
      || strtolower($text($payload['email'])) !== strtolower($text($vindi_user['email'] ?? ''))
      || $text($payload['code']) !== $text($vindi_user['code'] ?? '')
    ) {
      return true;
    }

    if (isset($payload['registry_code'])
      && $digits($payload['registry_code']) !== $digits($vindi_user['registry_code'] ?? '')
    ) {
      return true;
    }

    if (isset($payload['notes']) && $text($payload['notes']) !== $text($vindi_user['notes'] ?? '')) {
      return true;
    }

    $vindi_metadata = is_array($vindi_user['metadata'] ?? null) ? $vindi_user['metadata'] : array();
    foreach ($payload['metadata'] ?? array() as $key => $value) {
      if ($text($value) !== $text($vindi_metadata[$key] ?? '')) {
        return true;
      }
    }

    $vindi_address = is_array($vindi_user['address'] ?? null) ? $vindi_user['address'] : array();
    foreach ($payload['address'] as $key => $value) {
      $current = $vindi_address[$key] ?? '';
      $equal = 'zipcode' === $key
        ? $digits($value) === $digits($current)
        : $text($value) === $text($current);
      if (!$equal) {
        return true;
      }
    }

    $vindi_phones = array();
    foreach ((array) ($vindi_user['phones'] ?? array()) as $phone) {
      if (!empty($phone['id'])) {
        $vindi_phones[$phone['id']] = $digits($phone['number'] ?? '');
      }
    }
    foreach ($payload['phones'] as $phone) {
      if (empty($phone['id']) || !isset($vindi_phones[$phone['id']])
        || $vindi_phones[$phone['id']] !== $digits($phone['number'])
      ) {
        return true;
      }
    }

    return false;
  }

  /**
   * Build the `phones` payload, reusing the ids of the phones the customer
   * already has in Vindi.
   *
   * Vindi appends every phone sent without an `id`, and it may change the
   * `phone_type` we send (a cellphone saved as billing phone comes back as
   * "mobile"). Matching only by type left the phone without id on every
   * checkout, piling up records until the "no máximo 3 registros" error.
   * So the match is by number first and by type as a fallback.
   *
   * @param WC_Customer $customer
   * @param array       $vindi_phones Phones returned by Vindi for the customer.
   *
   * @return array
   */
  private function build_phones($customer, $vindi_phones = [])
  {
    $candidates = array(
      'mobile'   => $customer->get_meta('billing_cellphone'),
      'landline' => $customer->get_billing_phone(),
    );
    $country = $customer->get_billing_country();

    $phones = [];
    $used_ids = [];
    foreach ($candidates as $type => $raw) {
      $number = $this->normalize_phone($raw, $country);
      if (!$number) {
        continue;
      }

      if (in_array($number, array_column($phones, 'number'), true)) {
        continue;
      }

      $phone = array(
        'phone_type' => $type,
        'number'     => $number,
      );

      $id = $this->find_vindi_phone_id($vindi_phones, 'number', $number, $used_ids)
        ?: $this->find_vindi_phone_id($vindi_phones, 'phone_type', $type, $used_ids);
      if ($id) {
        $phone['id'] = $id;
        $used_ids[] = $id;
      }

      $phones[] = $phone;
    }

    return $phones;
  }

  /**
   * Put the phone in the format Vindi expects (country code + number, digits
   * only) without adding the country code twice.
   *
   * - "+…" or "00…": the number already carries its country code.
   * - Brazil: 10/11 digits (DDD + number) get "55"; 12/13 digits starting
   *   with "55" already have it. A leading trunk "0" (e.g. "011…") is dropped.
   * - Other countries: the country's calling code is added unless present.
   *
   * @param string $raw
   * @param string $country Billing country (ISO 3166-1 alpha-2).
   *
   * @return string
   */
  private function normalize_phone($raw, $country = '')
  {
    $raw = trim((string) $raw);
    $digits = preg_replace('/\D+/', '', $raw);
    if ('' === $digits) {
      return '';
    }

    if (0 === strpos($raw, '+')) {
      return $digits;
    }
    if (0 === strpos($digits, '00')) {
      return substr($digits, 2);
    }

    $country = strtoupper((string) $country);
    if ('' === $country || 'BR' === $country) {
      $local = ltrim($digits, '0');
      $length = strlen($local);
      if (10 === $length || 11 === $length) {
        return '55' . $local;
      }
      if ((12 === $length || 13 === $length) && 0 === strpos($local, '55')) {
        return $local;
      }
      return $digits;
    }

    $calling_code = '';
    if (function_exists('WC') && WC()->countries && method_exists(WC()->countries, 'get_country_calling_code')) {
      $calling_code = WC()->countries->get_country_calling_code($country);
      $calling_code = preg_replace('/\D+/', '', is_array($calling_code) ? (string) reset($calling_code) : (string) $calling_code);
    }
    if ('' === $calling_code || 0 === strpos($digits, $calling_code)) {
      return $digits;
    }

    return $calling_code . ltrim($digits, '0');
  }

  private function find_vindi_phone_id($vindi_phones, $field, $value, $used_ids)
  {
    foreach ((array) $vindi_phones as $vindi_phone) {
      if (empty($vindi_phone['id']) || in_array($vindi_phone['id'], $used_ids, true)) {
        continue;
      }
      $current = (string) ($vindi_phone[$field] ?? '');
      if ('number' === $field) {
        $current = preg_replace('/\D+/', '', $current);
      }
      if ($current === (string) $value) {
        return $vindi_phone['id'];
      }
    }

    return null;
  }

  /**
   * When a user is deleted within the WP, it is reflected in the Vindi.
   *
   * @since 1.0.0
   * @version 1.0.0
   */

  function delete($user_id)
  {

    $vindi_customer_id = get_user_meta($user_id, 'vindi_customer_id', true);

    // Check meta Vindi ID
    if (empty($vindi_customer_id)) {

      return;
    }

    // Check user exists in Vindi
    $vindiUser = $this->routes->findCustomerById($vindi_customer_id);
    if (!$vindiUser) {

      return;
    }

    // Delete customer profile
    $deletedUser = $this->routes->deleteCustomer(
      $vindi_customer_id
    );

    return $deletedUser;
  }
}
