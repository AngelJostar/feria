// SPDX-License-Identifier: MIT
pragma solidity 0.8.30;

import {ERC20} from "@openzeppelin/contracts/token/ERC20/ERC20.sol";
import {ERC20Burnable} from "@openzeppelin/contracts/token/ERC20/extensions/ERC20Burnable.sol";
import {ERC20Pausable} from "@openzeppelin/contracts/token/ERC20/extensions/ERC20Pausable.sol";
import {AccessControlDefaultAdminRules} from "@openzeppelin/contracts/access/extensions/AccessControlDefaultAdminRules.sol";

/**
 * @title Feria MX$
 * @notice Token candidate for Base Mainnet and local testing.
 * @dev Authorized minters may issue additional tokens without a predefined
 * economic supply cap. Amounts and total supply remain bounded by uint256.
 * No reserve backing, peso parity, or guaranteed redemption is implemented.
 * Initial supply is zero; operational roles must be granted explicitly.
 * This contract does not migrate balances from MX$ Testnet or legacy MXNT.
 */
contract MXDollar is ERC20, ERC20Burnable, ERC20Pausable, AccessControlDefaultAdminRules {
    bytes32 public constant MINTER_ROLE = keccak256("MINTER_ROLE");
    bytes32 public constant PAUSER_ROLE = keccak256("PAUSER_ROLE");

    error UnsupportedChain(uint256 chainId);

    /**
     * @param initialAdmin Nonzero account that manages operational roles.
     */
    constructor(address initialAdmin)
        ERC20("Feria MX$", "MX$")
        AccessControlDefaultAdminRules(1 days, initialAdmin)
    {
        if (block.chainid != 8453 && block.chainid != 31337) {
            revert UnsupportedChain(block.chainid);
        }
    }

    function decimals() public pure override returns (uint8) {
        return 6;
    }

    function mint(address recipient, uint256 amount) external onlyRole(MINTER_ROLE) {
        _mint(recipient, amount);
    }

    function pause() external onlyRole(PAUSER_ROLE) {
        _pause();
    }

    function unpause() external onlyRole(PAUSER_ROLE) {
        _unpause();
    }

    function _update(address from, address to, uint256 amount) internal override(ERC20, ERC20Pausable) {
        super._update(from, to, amount);
    }
}
