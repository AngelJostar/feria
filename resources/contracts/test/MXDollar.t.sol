// SPDX-License-Identifier: MIT
pragma solidity 0.8.30;

import {MXDollar} from "../src/MXDollar.sol";
import {MXNTTestnet} from "../src/MXNTTestnet.sol";

interface MXDollarCandidateVm {
    function chainId(uint256 newChainId) external;
    function prank(address sender) external;
    function expectRevert(bytes calldata revertData) external;
    function warp(uint256 newTimestamp) external;
}

contract MXDollarTest {
    MXDollarCandidateVm private constant vm = MXDollarCandidateVm(address(uint160(uint256(keccak256("hevm cheat code")))));
    bytes32 private constant MINTER_ROLE = keccak256("MINTER_ROLE");
    bytes32 private constant PAUSER_ROLE = keccak256("PAUSER_ROLE");
    bytes32 private constant ADMIN_ROLE = bytes32(0);
    address private constant MINTER = address(0x1001);
    address private constant PAUSER = address(0x1002);
    address private constant ALICE = address(0x2001);
    address private constant EXTERNAL_WALLET = address(0x2002);
    address private constant SPENDER = address(0x2003);
    address private constant NEXT_ADMIN = address(0x3001);
    uint256 private constant UNIT = 1_000_000;

    MXDollar private token;

    function setUp() public {
        vm.chainId(31337);
        token = new MXDollar(address(this));
    }

    function testStartsWithMXDollarMetadataSixDecimalsAndZeroSupply() public view {
        require(keccak256(bytes(token.name())) == keccak256(bytes("Feria MX$")), "Unexpected token name");
        require(keccak256(bytes(token.symbol())) == keccak256(bytes("MX$")), "Unexpected token symbol");
        require(token.decimals() == 6, "Amounts must use six decimal places");
        require(token.totalSupply() == 0, "Deployment must not issue tokens");
        require(token.balanceOf(address(this)) == 0, "Administrator must start without tokens");
        require(!token.paused(), "Transfers must initially be available");
    }

    function testDeploymentDoesNotRenameOrCopyLegacyBalances() public {
        MXNTTestnet legacy = new MXNTTestnet(address(this));
        legacy.grantRole(MINTER_ROLE, address(this));
        legacy.mint(ALICE, 500 * UNIT);

        require(keccak256(bytes(legacy.symbol())) == keccak256(bytes("MXNT")), "Legacy symbol must remain unchanged");
        require(legacy.balanceOf(ALICE) == 500 * UNIT, "Legacy balance must remain unchanged");
        require(token.balanceOf(ALICE) == 0, "Legacy tokens must not become MX$ implicitly");
        require(token.totalSupply() == 0, "Legacy supply must not become MX$ implicitly");
    }

    function testAdministratorMustExplicitlyAssignOperationalRoles() public {
        require(token.defaultAdmin() == address(this), "Wrong initial administrator");
        require(!token.hasRole(MINTER_ROLE, address(this)), "Administrator must not implicitly mint");
        require(!token.hasRole(PAUSER_ROLE, address(this)), "Administrator must not implicitly pause");
        _expectUnauthorized(address(this), MINTER_ROLE);
        token.mint(ALICE, UNIT);
        _expectUnauthorized(address(this), PAUSER_ROLE);
        token.pause();

        _expectUnauthorized(ALICE, ADMIN_ROLE);
        vm.prank(ALICE);
        token.grantRole(MINTER_ROLE, ALICE);
        require(token.totalSupply() == 0, "Rejected mint must preserve supply");
    }

    function testMintRequiresActivePermissionAndPreservesExactAmounts() public {
        _expectUnauthorized(ALICE, MINTER_ROLE);
        vm.prank(ALICE);
        token.mint(ALICE, UNIT);

        _mint(ALICE, 12_345_678);
        require(token.balanceOf(ALICE) == 12_345_678, "Mint must credit exact units");
        require(token.totalSupply() == 12_345_678, "Mint must increase supply exactly");

        token.revokeRole(MINTER_ROLE, MINTER);
        _expectUnauthorized(MINTER, MINTER_ROLE);
        vm.prank(MINTER);
        token.mint(ALICE, UNIT);
        require(token.totalSupply() == 12_345_678, "Revoked minter must not issue tokens");
    }

    function testAuthorizedMinterCanIssueSuccessiveAmountsToDifferentRecipients() public {
        _mint(ALICE, 12_345_678);
        _mint(EXTERNAL_WALLET, 90_123_456);
        _mint(ALICE, 1);

        require(token.balanceOf(ALICE) == 12_345_679, "Successive mints must credit exact units");
        require(token.balanceOf(EXTERNAL_WALLET) == 90_123_456, "Each recipient must receive its own amount");
        require(token.totalSupply() == 102_469_135, "Supply must include every successful mint");
        require(token.balanceOf(ALICE) + token.balanceOf(EXTERNAL_WALLET) == token.totalSupply(), "Held balances must equal supply");
    }

    function testSupplyRemainsBoundedByUint256AndOverflowCannotCreditTokens() public {
        _mint(ALICE, type(uint256).max);
        require(token.totalSupply() == type(uint256).max, "No smaller economic cap is configured");

        vm.expectRevert(abi.encodeWithSignature("Panic(uint256)", 0x11));
        vm.prank(MINTER);
        token.mint(EXTERNAL_WALLET, 1);
        require(token.totalSupply() == type(uint256).max, "Overflow must preserve existing supply");
        require(token.balanceOf(EXTERNAL_WALLET) == 0, "Overflow must not credit recipient");

        vm.prank(ALICE);
        token.burn(1);
        _mint(EXTERNAL_WALLET, 1);
        require(token.balanceOf(ALICE) == type(uint256).max - 1, "Burn must debit exact units");
        require(token.balanceOf(EXTERNAL_WALLET) == 1, "Mint within uint256 bounds must succeed");
        require(token.totalSupply() == type(uint256).max, "Reissue must preserve uint256 bound");
    }

    function testMinterAndPauserPermissionsRemainSeparate() public {
        token.grantRole(MINTER_ROLE, MINTER);
        token.grantRole(PAUSER_ROLE, PAUSER);
        _expectUnauthorized(MINTER, PAUSER_ROLE);
        vm.prank(MINTER);
        token.pause();
        _expectUnauthorized(PAUSER, MINTER_ROLE);
        vm.prank(PAUSER);
        token.mint(ALICE, UNIT);
        require(token.totalSupply() == 0, "Rejected operations must preserve supply");
        require(!token.paused(), "Minter must not pause transfers");
    }

    function testHolderCanTransferToAnExternalWalletWithoutChangingSupply() public {
        _mint(ALICE, 10 * UNIT);
        vm.prank(ALICE);
        require(token.transfer(EXTERNAL_WALLET, 1_234_567), "External transfer should succeed");
        require(token.balanceOf(ALICE) == 8_765_433, "Transfer must debit exact units");
        require(token.balanceOf(EXTERNAL_WALLET) == 1_234_567, "Recipient must receive exact units");
        require(token.totalSupply() == 10 * UNIT, "Transfer must preserve supply");
    }

    function testHolderBurnReducesSupplyAndDoesNotGrantConfiscationPower() public {
        _mint(ALICE, 2 * UNIT);
        vm.prank(ALICE);
        token.burn(1_234_567);
        require(token.balanceOf(ALICE) == 765_433, "Burn must debit exact units");
        require(token.totalSupply() == 765_433, "Burn must reduce supply exactly");

        vm.expectRevert(abi.encodeWithSignature("ERC20InsufficientAllowance(address,uint256,uint256)", address(this), 0, 1));
        token.burnFrom(ALICE, 1);
        require(token.balanceOf(ALICE) == 765_433, "Administrator must not confiscate tokens");
    }

    function testDelegatedTransferAndBurnRequireAndConsumeAllowance() public {
        _mint(ALICE, 10 * UNIT);
        vm.expectRevert(abi.encodeWithSignature("ERC20InsufficientAllowance(address,uint256,uint256)", SPENDER, 0, 1));
        vm.prank(SPENDER);
        token.transferFrom(ALICE, EXTERNAL_WALLET, 1);

        vm.prank(ALICE);
        token.approve(SPENDER, 2 * UNIT);
        vm.prank(SPENDER);
        token.transferFrom(ALICE, EXTERNAL_WALLET, 1_000_001);
        vm.prank(SPENDER);
        token.burnFrom(ALICE, 654_321);

        require(token.balanceOf(ALICE) == 8_345_678, "Delegated operations must debit exact units");
        require(token.balanceOf(EXTERNAL_WALLET) == 1_000_001, "Delegated transfer must credit exact units");
        require(token.allowance(ALICE, SPENDER) == 345_678, "Both operations must consume allowance");
        require(token.totalSupply() == 9_345_679, "Only burn may reduce supply");
    }

    function testPauseBlocksAllBalanceChangesAndResumeRestoresTransfers() public {
        _mint(ALICE, 10 * UNIT);
        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(ALICE);
        token.approve(SPENDER, 5 * UNIT);
        vm.prank(PAUSER);
        token.pause();

        _expectPaused();
        vm.prank(MINTER);
        token.mint(ALICE, UNIT);
        _expectPaused();
        vm.prank(ALICE);
        token.transfer(EXTERNAL_WALLET, UNIT);
        _expectPaused();
        vm.prank(SPENDER);
        token.transferFrom(ALICE, EXTERNAL_WALLET, UNIT);
        _expectPaused();
        vm.prank(ALICE);
        token.burn(UNIT);
        _expectPaused();
        vm.prank(SPENDER);
        token.burnFrom(ALICE, UNIT);
        require(token.allowance(ALICE, SPENDER) == 5 * UNIT, "Paused operations must preserve allowance");
        require(token.totalSupply() == 10 * UNIT, "Paused operations must preserve supply");

        _expectUnauthorized(ALICE, PAUSER_ROLE);
        vm.prank(ALICE);
        token.unpause();
        vm.prank(PAUSER);
        token.unpause();
        vm.prank(ALICE);
        token.transfer(EXTERNAL_WALLET, UNIT);
        require(token.balanceOf(EXTERNAL_WALLET) == UNIT, "Authorized resume must restore transfers");
    }

    function testAdministratorTransferRequiresDelayAndNomineeAcceptance() public {
        require(token.defaultAdminDelay() == 1 days, "Administrator transfer needs one-day delay");
        token.beginDefaultAdminTransfer(NEXT_ADMIN);
        (address nominee, uint48 schedule) = token.pendingDefaultAdmin();
        require(nominee == NEXT_ADMIN, "Wrong administrator nominee");
        require(schedule == block.timestamp + 1 days, "Transfer delay must not be shortened");

        vm.expectRevert(abi.encodeWithSignature("AccessControlEnforcedDefaultAdminDelay(uint48)", schedule));
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();
        vm.warp(uint256(schedule) + 1);
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();
        require(token.defaultAdmin() == NEXT_ADMIN, "Nominee must accept after delay");

        _expectUnauthorized(address(this), ADMIN_ROLE);
        token.grantRole(MINTER_ROLE, MINTER);
    }

    function testRevokedPauserCannotPauseOrResume() public {
        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(PAUSER);
        token.pause();
        token.revokeRole(PAUSER_ROLE, PAUSER);
        _expectUnauthorized(PAUSER, PAUSER_ROLE);
        vm.prank(PAUSER);
        token.unpause();
        require(token.paused(), "Revoked pauser must not resume transfers");

        token.grantRole(PAUSER_ROLE, address(this));
        token.unpause();
        _expectUnauthorized(PAUSER, PAUSER_ROLE);
        vm.prank(PAUSER);
        token.pause();
        require(!token.paused(), "Revoked pauser must not pause transfers");
    }

    function testDeploymentRequiresNonzeroAdministrator() public {
        vm.expectRevert(abi.encodeWithSignature("AccessControlInvalidDefaultAdmin(address)", address(0)));
        new MXDollar(address(0));
    }

    function testDeploymentAllowsBaseMainnetWithZeroSupply() public {
        vm.chainId(8453);
        MXDollar baseToken = new MXDollar(NEXT_ADMIN);
        require(baseToken.defaultAdmin() == NEXT_ADMIN, "Wrong Base Mainnet administrator");
        require(baseToken.totalSupply() == 0, "Base Mainnet deployment must not issue tokens");
    }

    function testDeploymentRejectsSepoliaAndOtherUnsupportedChains() public {
        uint256[4] memory unsupportedChains = [uint256(1), 84532, 137, 11155111];
        for (uint256 i = 0; i < unsupportedChains.length; i++) {
            vm.chainId(unsupportedChains[i]);
            vm.expectRevert(abi.encodeWithSelector(MXDollar.UnsupportedChain.selector, unsupportedChains[i]));
            new MXDollar(address(this));
        }
    }

    function testFuzzTransfersAndBurnsConserveExactSupply(uint96 issued, uint96 transferSeed, uint96 burnSeed) public {
        uint256 amount = uint256(issued);
        uint256 transferred = uint256(transferSeed) % (amount + 1);
        uint256 burned = uint256(burnSeed) % (transferred + 1);
        _mint(ALICE, amount);
        vm.prank(ALICE);
        token.transfer(EXTERNAL_WALLET, transferred);
        vm.prank(EXTERNAL_WALLET);
        token.burn(burned);

        require(token.balanceOf(ALICE) == amount - transferred, "Transfer must debit exact units");
        require(token.balanceOf(EXTERNAL_WALLET) == transferred - burned, "Burn must debit exact units");
        require(token.totalSupply() == amount - burned, "Only burn may reduce supply");
        require(token.balanceOf(ALICE) + token.balanceOf(EXTERNAL_WALLET) == token.totalSupply(), "Supply must equal held tokens");
    }

    function _mint(address recipient, uint256 amount) private {
        token.grantRole(MINTER_ROLE, MINTER);
        vm.prank(MINTER);
        token.mint(recipient, amount);
    }

    function _expectUnauthorized(address caller, bytes32 role) private {
        vm.expectRevert(abi.encodeWithSignature("AccessControlUnauthorizedAccount(address,bytes32)", caller, role));
    }

    function _expectPaused() private {
        vm.expectRevert(abi.encodeWithSignature("EnforcedPause()"));
    }
}
