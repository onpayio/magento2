<?php

/**
 * OnPay Magento2 module
 *
 * @category  Payment_Method
 * @package   OnPay_Magento2
 * @copyright OnPay
 *
 * @magento-module
 * Plugin Name: OnPay Magento2
 * Plugin URI: https://onpay.io
 * Description: Collect payments using OnPay.io as PSP
 * Author URI: https://onpay.io
 */

declare(strict_types=1);

namespace OnPay\Magento2\Model;

use Magento\Framework\Session\SessionManagerInterface;
use OnPay\AuthStateStorageInterface;

/**
 * Keeps the OAuth2 CSRF state and PKCE code verifier in the visitor's session,
 * so they survive the redirect to OnPay and back.
 */
class OnPayAuthStateStorage implements AuthStateStorageInterface
{
    const SESSION_KEY_STATE = 'onpay_oauth2_state';
    const SESSION_KEY_CODE_VERIFIER = 'onpay_oauth2_code_verifier';

    /**
     * @var SessionManagerInterface
     */
    protected $session;

    /**
     * @param SessionManagerInterface $session
     */
    public function __construct(SessionManagerInterface $session)
    {
        $this->session = $session;
    }

    public function saveState(string $state): void
    {
        $this->session->setData(self::SESSION_KEY_STATE, $state);
    }

    public function getState(): ?string
    {
        $state = $this->session->getData(self::SESSION_KEY_STATE);
        return is_string($state) && $state !== '' ? $state : null;
    }

    public function saveCodeVerifier(string $codeVerifier): void
    {
        $this->session->setData(self::SESSION_KEY_CODE_VERIFIER, $codeVerifier);
    }

    public function getCodeVerifier(): ?string
    {
        $codeVerifier = $this->session->getData(self::SESSION_KEY_CODE_VERIFIER);
        return is_string($codeVerifier) && $codeVerifier !== '' ? $codeVerifier : null;
    }

    public function clear(): void
    {
        $this->session->unsetData(self::SESSION_KEY_STATE);
        $this->session->unsetData(self::SESSION_KEY_CODE_VERIFIER);
    }
}
