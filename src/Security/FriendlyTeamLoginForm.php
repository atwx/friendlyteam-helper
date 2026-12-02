<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Security;

use Atwx\FriendlyTeam\Control\FriendlyTeamController;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\FormAction;
use SilverStripe\Forms\HiddenField;
use SilverStripe\Security\LoginForm;

/**
 * A single button that starts the round trip to FriendlyTeam.
 */
class FriendlyTeamLoginForm extends LoginForm
{
    private static array $allowed_actions = ['startFriendlyTeam'];

    public function __construct($controller, $authenticatorClass, $name)
    {
        $this->setController($controller);
        $this->setAuthenticatorClass($authenticatorClass);
        parent::__construct($controller, $name, $this->getFormFields(), $this->getFormActions());
        $this->setTemplate(self::class);
    }

    public function getFormFields(): FieldList
    {
        $request = $this->getRequest();
        $backURL = $request->getVar('BackURL') ?: $request->getSession()->get('BackURL');
        $fields = FieldList::create(
            HiddenField::create('AuthenticationMethod', null, $this->getAuthenticatorClass(), $this)
        );
        if (is_string($backURL) && $backURL !== '') {
            $fields->push(HiddenField::create('BackURL', 'BackURL', $backURL));
        }
        return $fields;
    }

    public function getFormActions(): FieldList
    {
        return FieldList::create(
            FormAction::create(
                'startFriendlyTeam',
                _t(self::class . '.BUTTON', 'Sign in with FriendlyTeam')
            )->addExtraClass('btn btn-primary w-full')
        );
    }

    public function startFriendlyTeam(array $data = []): HTTPResponse
    {
        $backURL = is_string($data['BackURL'] ?? null) ? $data['BackURL'] : '';
        return $this->getController()->redirect(FriendlyTeamController::loginLink($backURL));
    }

    public function getAuthenticatorName(): string
    {
        return _t(FriendlyTeamAuthenticator::class . '.TITLE', 'FriendlyTeam');
    }
}
