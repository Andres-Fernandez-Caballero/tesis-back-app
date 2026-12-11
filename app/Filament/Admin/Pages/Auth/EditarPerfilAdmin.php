<?php

namespace App\Filament\Admin\Pages\Auth;

use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Pages\Auth\EditProfile;

/**
 * Perfil del admin: cambiar nombre, email y contraseña. Como en los paneles del local y
 * del masajista, para cambiar la contraseña se pide la actual y un mínimo de 8 caracteres.
 */
class EditarPerfilAdmin extends EditProfile
{
    public function form(Form $form): Form
    {
        return $form->schema([
            $this->getNameFormComponent(),
            $this->getEmailFormComponent(),
            $this->getCurrentPasswordFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
        ]);
    }

    protected function getCurrentPasswordFormComponent(): Component
    {
        return TextInput::make('current_password')
            ->label('Contraseña actual')
            ->password()
            ->revealable()
            ->requiredWith('password')
            ->currentPassword()
            ->dehydrated(false)
            ->validationMessages(['current_password' => 'La contraseña actual es incorrecta.']);
    }

    protected function getPasswordFormComponent(): Component
    {
        return parent::getPasswordFormComponent()
            ->label('Nueva contraseña')
            ->minLength(8);
    }
}
