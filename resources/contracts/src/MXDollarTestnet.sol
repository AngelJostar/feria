// SPDX-License-Identifier: MIT
pragma solidity 0.8.30;

import {ERC20} from "@openzeppelin/contracts/token/ERC20/ERC20.sol";
import {ERC20Burnable} from "@openzeppelin/contracts/token/ERC20/extensions/ERC20Burnable.sol";
import {ERC20Pausable} from "@openzeppelin/contracts/token/ERC20/extensions/ERC20Pausable.sol";
import {AccessControlDefaultAdminRules} from "@openzeppelin/contracts/access/extensions/AccessControlDefaultAdminRules.sol";

/**
 * @title Feria MX$ Testnet
 * @notice Experimental token for Base Sepolia and local testing. No monetary value.
 * @dev No reserve backing, peso parity, or redemption right is implemented or
 * promised by this prototype. The initial supply is zero and operational roles
 * must be granted explicitly by the administrator. This is a separate contract;
 * it does not rename, convert, or migrate balances from the legacy MXNT token.
 */
contract MXDollarTestnet is ERC20, ERC20Burnable, ERC20Pausable, AccessControlDefaultAdminRules {
    bytes32 public constant MINTER_ROLE = keccak256("MINTER_ROLE");
    bytes32 public constant PAUSER_ROLE = keccak256("PAUSER_ROLE");

    error UnsupportedChain(uint256 chainId);

    constructor(address initialAdmin)
        ERC20("Feria MX$ Testnet", "MX$")
        AccessControlDefaultAdminRules(1 days, initialAdmin)
    {
        if (block.chainid != 84532 && block.chainid != 31337) {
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
