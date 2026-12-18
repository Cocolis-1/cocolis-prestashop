<?php
/**
 * 2007-2020 PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 *  @author    PrestaShop SA <contact@prestashop.com>
 *  @copyright 2007-2020 PrestaShop SA
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 *  International Registered Trademark & Property of PrestaShop SA
 */

class CocolisWebhooksModuleFrontController extends ModuleFrontController
{
    protected $maintenance = false;

    public function initContent()
    {
    }

    public function postProcess()
    {
        // Cocolis posts a signed JSON payload
        $body = (string) file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_X_COCOLIS_SIGNATURE']) ? $_SERVER['HTTP_X_COCOLIS_SIGNATURE'] : '';
        if (!$this->module->isValidWebhookSignature($body, $signature)) {
            header('HTTP/1.1 401 Unauthorized');
            echo json_encode(['success' => false, 'error' => 'Invalid webhook signature']);
            exit;
        }

        $payload = json_decode($body, true);
        $orderid = isset($payload['external_id']) ? (int) $payload['external_id'] : 0;
        $event = isset($payload['event']) ? (string) $payload['event'] : '';

        if (empty($event) || empty($orderid)) {
            echo('Event or order ID missing from Webhook');
            exit;
        }

        $order = new Order($orderid);
        $carrier = new Carrier((int) $order->id_carrier);
        if (!Validate::isLoadedObject($order) || $carrier->external_module_name !== $this->module->name) {
            header('HTTP/1.1 404 Not Found');
            echo json_encode(['success' => false, 'error' => 'Unknown Cocolis order']);
            exit;
        }

        $shipped = (int) Configuration::get('PS_OS_SHIPPING');
        $paid = (int) Configuration::get('PS_OS_PAYMENT');

        switch ($event) {
            case 'offer_accepted':
                // A carrier takes the delivery
                $this->setOrderState($order, $shipped, true);
                break;

            case 'offer_completed':
                $this->setOrderState($order, (int) Configuration::get('PS_OS_DELIVERED'), true);
                break;

            case 'offer_cancelled':
                // The ride is published again and waits for another carrier: the order is no longer shipped
                if ((int) $order->current_state === $shipped) {
                    $this->setOrderState($order, $paid, false);
                }
                break;

            case 'ride_expired':
                // No carrier took the ride: the merchant has to ship the order another way
                if (in_array((int) $order->current_state, array($paid, $shipped), true)) {
                    $this->setOrderState($order, (int) Configuration::get('PS_OS_ERROR'), false);
                }
                break;
        }
        echo json_encode(['success' => true]);

        PrestaShopLogger::addLog('Webhook ' . $event . ' intercepté par le module Cocolis pour la commande ' . $orderid);
        Db::getInstance()->insert('cocolis_order_history', [
            'order_id' => $orderid,
            'comment' => pSQL($event),
            'created_at' => date('Y-m-d'),
            'webhook_params' => pSQL(json_encode($payload)),
        ]);
        exit;
    }

    /**
     * Change the state of an order, unless it already has it: Cocolis may send a webhook again.
     *
     * @param Order $order
     * @param int   $id_order_state
     * @param bool  $notify_customer Send the e-mail of the new state to the customer
     */
    protected function setOrderState($order, $id_order_state, $notify_customer)
    {
        if ($id_order_state <= 0 || (int) $order->current_state === $id_order_state) {
            return;
        }

        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState($id_order_state, $order);
        if ($notify_customer) {
            $history->addWithemail(true);
        } else {
            $history->add();
        }
    }
}
