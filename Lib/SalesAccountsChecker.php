<?php

namespace FacturaScripts\Plugins\AmazonImport\Lib;

use FacturaScripts\Core\Base\DataBase\DataBaseWhere;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Cuenta;
use FacturaScripts\Dinamic\Model\CuentaEspecial;
use FacturaScripts\Dinamic\Model\Ejercicio;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Comprueba que un ejercicio tiene las cuentas y subcuentas que FacturaScripts necesita
 * para contabilizar facturas de venta, y crea las que falten.
 *
 * El núcleo crea al vuelo las subcuentas de clientes e impuestos (si existe su cuenta especial),
 * pero nunca la de ventas: si falta, elimina el asiento y la factura queda sin contabilizar.
 */
class SalesAccountsChecker
{
    /** Cuentas del Plan General Contable usadas cuando no hay ninguna marcada como especial. */
    const SPECIAL_ACCOUNTS = [
        'CLIENT' => ['code' => '430', 'description' => 'Clientes'],
        'IVAREP' => ['code' => '477', 'description' => 'Hacienda pública, IVA repercutido'],
        'VENTAS' => ['code' => '700', 'description' => 'Ventas de mercaderías'],
    ];

    /** @var bool[] resultado de la comprobación por ejercicio */
    protected $checked = [];

    /**
     * Devuelve true si el ejercicio está preparado para contabilizar ventas.
     */
    public function check(string $codejercicio): bool
    {
        if (!isset($this->checked[$codejercicio])) {
            $this->checked[$codejercicio] = $this->checkExercise($codejercicio);
        }

        return $this->checked[$codejercicio];
    }

    /**
     * Olvida las comprobaciones. Necesario tras un rollback, que deshace las cuentas creadas.
     */
    public function reset(): void
    {
        $this->checked = [];
    }

    protected function checkExercise(string $codejercicio): bool
    {
        // si el ejercicio está cerrado o no tiene plan contable, es el núcleo quien avisa al contabilizar
        $exercise = new Ejercicio();
        if (false === $exercise->load($codejercicio) || false === $exercise->isOpened() || false === $exercise->hasAccountingPlan()) {
            return false;
        }

        $result = true;
        foreach (self::SPECIAL_ACCOUNTS as $special => $default) {
            if (false === $this->checkSpecialAccount($exercise, $special, $default['code'], $default['description'])) {
                Tools::log()->error('amazon-account-create-error', [
                    '%account%' => $special,
                    '%exercise%' => $codejercicio
                ]);
                $result = false;
            }
        }

        return $result;
    }

    protected function checkSpecialAccount(Ejercicio $exercise, string $special, string $code, string $description): bool
    {
        // las subcuentas de cliente las crea el núcleo, pero necesita la cuenta especial
        $needsSubaccount = $special !== 'CLIENT';
        if ($needsSubaccount && $this->hasSpecialSubaccount($exercise, $special)) {
            return true;
        }

        $account = $this->getOrCreateAccount($exercise, $special, $code, $description);
        if (null === $account) {
            return false;
        }

        return !$needsSubaccount || $this->createSubaccount($exercise, $account, $special);
    }

    /**
     * Misma búsqueda que hace el núcleo: subcuenta marcada como especial
     * o, si no hay, la primera subcuenta de la primera cuenta especial.
     */
    protected function hasSpecialSubaccount(Ejercicio $exercise, string $special): bool
    {
        $where = [
            new DataBaseWhere('codejercicio', $exercise->codejercicio),
            new DataBaseWhere('codcuentaesp', $special)
        ];

        $subaccount = new Subcuenta();
        if ($subaccount->loadWhere($where, ['codsubcuenta' => 'ASC'])) {
            return true;
        }

        $account = new Cuenta();
        return $account->loadWhere($where, ['codcuenta' => 'ASC']) && count($account->getSubcuentas()) > 0;
    }

    protected function getOrCreateAccount(Ejercicio $exercise, string $special, string $code, string $description): ?Cuenta
    {
        // ¿ya hay una cuenta especial?
        $account = new Cuenta();
        $where = [
            new DataBaseWhere('codejercicio', $exercise->codejercicio),
            new DataBaseWhere('codcuentaesp', $special)
        ];
        if ($account->loadWhere($where, ['codcuenta' => 'ASC'])) {
            return $account;
        }

        if (false === $this->checkSpecialType($special, $description)) {
            return null;
        }

        // ¿existe la cuenta, pero sin marcar como especial?
        $where = [
            new DataBaseWhere('codejercicio', $exercise->codejercicio),
            new DataBaseWhere('codcuenta', $code)
        ];
        if (false === $account->loadWhere($where)) {
            $account = new Cuenta();
            $account->codejercicio = $exercise->codejercicio;
            $account->codcuenta = $code;
            $account->descripcion = $description;
            $account->parent_codcuenta = $this->findParentCode($exercise, $code);
        } elseif (!empty($account->codcuentaesp)) {
            // tiene otro uso asignado por el usuario, no lo cambiamos
            return null;
        }

        $account->codcuentaesp = $special;
        if (false === $account->save()) {
            return null;
        }

        Tools::log()->notice('amazon-account-ready', [
            '%code%' => $account->codcuenta,
            '%account%' => $special,
            '%exercise%' => $exercise->codejercicio
        ]);
        return $account;
    }

    protected function createSubaccount(Ejercicio $exercise, Cuenta $account, string $special): bool
    {
        // al marcar la cuenta como especial puede que ya se encuentre una de sus subcuentas
        if ($this->hasSpecialSubaccount($exercise, $special)) {
            return true;
        }

        if (false === $this->checkSpecialType($special, $account->descripcion)) {
            return false;
        }

        // por ejemplo 700 -> 7000000000
        $code = str_pad($account->codcuenta, $exercise->longsubcuenta, '0');
        $subaccount = new Subcuenta();
        $where = [
            new DataBaseWhere('codejercicio', $exercise->codejercicio),
            new DataBaseWhere('codsubcuenta', $code)
        ];
        if (false === $subaccount->loadWhere($where)) {
            $subaccount = new Subcuenta();
            $subaccount->codejercicio = $exercise->codejercicio;
            $subaccount->codcuenta = $account->codcuenta;
            $subaccount->idcuenta = $account->idcuenta;
            $subaccount->codsubcuenta = $code;
            $subaccount->descripcion = $account->descripcion;
        } elseif (!empty($subaccount->codcuentaesp)) {
            return false;
        }

        $subaccount->codcuentaesp = $special;
        if (false === $subaccount->save()) {
            return false;
        }

        Tools::log()->notice('amazon-subaccount-ready', [
            '%code%' => $subaccount->codsubcuenta,
            '%account%' => $special,
            '%exercise%' => $exercise->codejercicio
        ]);
        return true;
    }

    /**
     * El tipo de cuenta especial debe existir, ya que cuentas y subcuentas tienen una clave ajena a esa tabla.
     */
    protected function checkSpecialType(string $special, string $description): bool
    {
        $type = new CuentaEspecial();
        if ($type->load($special)) {
            return true;
        }

        $type->codcuentaesp = $special;
        $type->descripcion = $description;
        return $type->save();
    }

    /**
     * Devuelve el código de la cuenta existente más larga que sea prefijo del código: 700 -> 70 -> 7
     */
    protected function findParentCode(Ejercicio $exercise, string $code): ?string
    {
        for ($length = strlen($code) - 1; $length > 0; $length--) {
            $parent = new Cuenta();
            $where = [
                new DataBaseWhere('codejercicio', $exercise->codejercicio),
                new DataBaseWhere('codcuenta', substr($code, 0, $length))
            ];
            if ($parent->loadWhere($where)) {
                return $parent->codcuenta;
            }
        }

        return null;
    }
}
