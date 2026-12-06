// SPDX-License-Identifier: MIT
pragma solidity 0.8.30;

import {MXNTTestnet} from "../src/MXNTTestnet.sol";

interface Vm {
    function chainId(uint256 newChainId) external;
    function prank(address sender) external;
    function expectRevert(bytes calldata revertData) external;
    function warp(uint256 newTimestamp) external;
}

contract MXNTTestnetTest {
    Vm private constant vm = Vm(address(uint160(uint256(keccak256("hevm cheat code")))));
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

    MXNTTestnet private token;

    function setUp() public {
        vm.chainId(31337);
        token = new MXNTTestnet(address(this));
    }

    function testStartsWithNoSupplyAndSixDecimalTestnetMetadata() public view {
        require(token.totalSupply() == 0, "Deployment must not issue tokens");
        require(token.balanceOf(address(this)) == 0, "Administrator must start without tokens");
        require(token.decimals() == 6, "Amounts must use six decimal places");
        require(keccak256(bytes(token.name())) == keccak256(bytes("Feria MXNT Testnet")), "Name must identify Testnet");
        require(keccak256(bytes(token.symbol())) == keccak256(bytes("MXNT")), "Unexpected token symbol");
        require(!token.paused(), "Transfers must initially be available");
    }

    function testAdministratorDoesNotImplicitlyReceiveOperationalRoles() public {
        require(token.defaultAdmin() == address(this), "Wrong initial administrator");
        require(token.hasRole(ADMIN_ROLE, address(this)), "Initial administrator role missing");
        require(!token.hasRole(MINTER_ROLE, address(this)), "Administrator must not implicitly mint");
        require(!token.hasRole(PAUSER_ROLE, address(this)), "Administrator must not implicitly pause");

        _expectUnauthorized(address(this), MINTER_ROLE);
        token.mint(ALICE, UNIT);
        _expectUnauthorized(address(this), PAUSER_ROLE);
        token.pause();
    }

    function testUnprivilegedAccountCannotMintOrGrantItselfPermission() public {
        _expectUnauthorized(ALICE, MINTER_ROLE);
        vm.prank(ALICE);
        token.mint(ALICE, UNIT);

        _expectUnauthorized(ALICE, ADMIN_ROLE);
        vm.prank(ALICE);
        token.grantRole(MINTER_ROLE, ALICE);
        require(token.totalSupply() == 0, "Rejected mint must not change supply");
    }

    function testMintRequiresActiveExplicitPermission() public {
        token.grantRole(MINTER_ROLE, MINTER);
        vm.prank(MINTER);
        token.mint(ALICE, 12_345_678);
        require(token.balanceOf(ALICE) == 12_345_678, "Mint must preserve six-decimal amount");
        require(token.totalSupply() == 12_345_678, "Mint must increase supply exactly");

        token.revokeRole(MINTER_ROLE, MINTER);
        _expectUnauthorized(MINTER, MINTER_ROLE);
        vm.prank(MINTER);
        token.mint(ALICE, UNIT);
        require(token.totalSupply() == 12_345_678, "Revoked minter must not issue tokens");
    }

    function testMinterCannotAdministerRolesOrPause() public {
        token.grantRole(MINTER_ROLE, MINTER);
        _expectUnauthorized(MINTER, ADMIN_ROLE);
        vm.prank(MINTER);
        token.grantRole(PAUSER_ROLE, MINTER);

        _expectUnauthorized(MINTER, ADMIN_ROLE);
        vm.prank(MINTER);
        token.revokeRole(MINTER_ROLE, MINTER);

        _expectUnauthorized(MINTER, PAUSER_ROLE);
        vm.prank(MINTER);
        token.pause();
    }

    function testHolderCanTransferExactFractionToExternalWallet() public {
        _mint(ALICE, 10 * UNIT);
        vm.prank(ALICE);
        require(token.transfer(EXTERNAL_WALLET, 1_234_567), "Transfer should succeed");

        require(token.balanceOf(EXTERNAL_WALLET) == 1_234_567, "External wallet must receive exact amount");
        require(token.balanceOf(ALICE) == 8_765_433, "Sender must retain exact remainder");
        require(token.totalSupply() == 10 * UNIT, "Transfer must not change supply");
    }

    function testApprovedExternalTransferConsumesOnlyItsAllowance() public {
        _mint(ALICE, 10 * UNIT);
        vm.prank(ALICE);
        token.approve(SPENDER, 2_000_001);

        vm.prank(SPENDER);
        require(token.transferFrom(ALICE, EXTERNAL_WALLET, 1_000_001), "Approved transfer should succeed");
        require(token.balanceOf(EXTERNAL_WALLET) == 1_000_001, "Delegated transfer must be exact");
        require(token.balanceOf(ALICE) == 8_999_999, "Sender balance must decrease exactly");
        require(token.allowance(ALICE, SPENDER) == UNIT, "Only spent allowance should be consumed");
        require(token.totalSupply() == 10 * UNIT, "Delegated transfer must preserve supply");
    }

    function testExternalTransferCannotSpendWithoutAllowance() public {
        _mint(ALICE, UNIT);
        vm.expectRevert(abi.encodeWithSignature("ERC20InsufficientAllowance(address,uint256,uint256)", SPENDER, 0, 1));
        vm.prank(SPENDER);
        token.transferFrom(ALICE, EXTERNAL_WALLET, 1);
        require(token.balanceOf(ALICE) == UNIT, "Rejected spending must preserve holder balance");
        require(token.balanceOf(EXTERNAL_WALLET) == 0, "Rejected spending must not credit recipient");
    }

    function testHolderCanBurnOwnTokensAndReduceSupplyExactly() public {
        _mint(ALICE, 2 * UNIT);
        vm.prank(ALICE);
        token.burn(1_234_567);

        require(token.balanceOf(ALICE) == 765_433, "Burn must debit holder exactly");
        require(token.totalSupply() == 765_433, "Burn must reduce supply exactly");
    }

    function testAdministratorAndMinterCannotBurnAnotherHoldersTokensWithoutAllowance() public {
        _mint(ALICE, UNIT);
        vm.expectRevert(abi.encodeWithSignature("ERC20InsufficientAllowance(address,uint256,uint256)", address(this), 0, 1));
        token.burnFrom(ALICE, 1);

        vm.expectRevert(abi.encodeWithSignature("ERC20InsufficientAllowance(address,uint256,uint256)", MINTER, 0, 1));
        vm.prank(MINTER);
        token.burnFrom(ALICE, 1);
        require(token.balanceOf(ALICE) == UNIT, "Roles must not confer confiscation power");
        require(token.totalSupply() == UNIT, "Rejected burns must preserve supply");
    }

    function testDelegatedBurnRequiresAndConsumesHolderAllowance() public {
        _mint(ALICE, 2 * UNIT);
        vm.prank(ALICE);
        token.approve(SPENDER, UNIT);
        vm.prank(SPENDER);
        token.burnFrom(ALICE, 654_321);

        require(token.balanceOf(ALICE) == 1_345_679, "Delegated burn must debit exactly");
        require(token.totalSupply() == 1_345_679, "Delegated burn must reduce supply exactly");
        require(token.allowance(ALICE, SPENDER) == 345_679, "Burn must consume exact allowance");
    }

    function testPauseBlocksAllBalanceChangingOperationsWithoutConsumingAllowance() public {
        _mint(ALICE, 10 * UNIT);
        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(ALICE);
        token.approve(SPENDER, 5 * UNIT);
        vm.prank(PAUSER);
        token.pause();
        require(token.paused(), "Authorized pause should take effect");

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

        require(token.balanceOf(ALICE) == 10 * UNIT, "Paused operations must preserve balances");
        require(token.balanceOf(EXTERNAL_WALLET) == 0, "Paused transfers must not credit recipients");
        require(token.totalSupply() == 10 * UNIT, "Paused operations must preserve supply");
        require(token.allowance(ALICE, SPENDER) == 5 * UNIT, "Reverted operations must preserve allowance");
    }

    function testResumeRestoresMintTransfersAndBurns() public {
        _mint(ALICE, 10 * UNIT);
        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(ALICE);
        token.approve(SPENDER, 5 * UNIT);
        vm.prank(PAUSER);
        token.pause();
        vm.prank(PAUSER);
        token.unpause();

        vm.prank(MINTER);
        token.mint(ALICE, UNIT);
        vm.prank(ALICE);
        token.transfer(EXTERNAL_WALLET, UNIT);
        vm.prank(SPENDER);
        token.transferFrom(ALICE, EXTERNAL_WALLET, UNIT);
        vm.prank(ALICE);
        token.burn(UNIT);
        vm.prank(SPENDER);
        token.burnFrom(ALICE, UNIT);

        require(!token.paused(), "Authorized resume should take effect");
        require(token.balanceOf(ALICE) == 7 * UNIT, "Resumed operations must settle exactly");
        require(token.balanceOf(EXTERNAL_WALLET) == 2 * UNIT, "Both transfers must settle");
        require(token.totalSupply() == 9 * UNIT, "Only mint and burns should change supply");
        require(token.allowance(ALICE, SPENDER) == 3 * UNIT, "Delegated actions must consume allowance");
    }

    function testOnlyActivePauserCanPauseAndResume() public {
        _expectUnauthorized(ALICE, PAUSER_ROLE);
        vm.prank(ALICE);
        token.pause();

        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(PAUSER);
        token.pause();
        token.revokeRole(PAUSER_ROLE, PAUSER);
        _expectUnauthorized(PAUSER, PAUSER_ROLE);
        vm.prank(PAUSER);
        token.unpause();
        require(token.paused(), "Revoked pauser must not resume transfers");

        token.grantRole(PAUSER_ROLE, PAUSER);
        vm.prank(PAUSER);
        token.unpause();
        require(!token.paused(), "Reauthorized pauser must be able to resume");
    }

    function testZeroAddressCannotReceiveMintOrTransfer() public {
        _mint(ALICE, UNIT);
        vm.expectRevert(abi.encodeWithSignature("ERC20InvalidReceiver(address)", address(0)));
        vm.prank(MINTER);
        token.mint(address(0), UNIT);

        vm.expectRevert(abi.encodeWithSignature("ERC20InvalidReceiver(address)", address(0)));
        vm.prank(ALICE);
        token.transfer(address(0), UNIT);
        require(token.balanceOf(ALICE) == UNIT, "Invalid destination must not debit holder");
        require(token.totalSupply() == UNIT, "Invalid destination must not affect supply");
    }

    function testTransferAndBurnCannotExceedHolderBalance() public {
        _mint(ALICE, UNIT);
        bytes memory insufficientBalance = abi.encodeWithSignature("ERC20InsufficientBalance(address,uint256,uint256)", ALICE, UNIT, UNIT + 1);
        vm.expectRevert(insufficientBalance);
        vm.prank(ALICE);
        token.transfer(EXTERNAL_WALLET, UNIT + 1);
        vm.expectRevert(insufficientBalance);
        vm.prank(ALICE);
        token.burn(UNIT + 1);
        require(token.totalSupply() == UNIT, "Insufficient balance must not change supply");
    }

    function testAdministratorTransferRequiresDelayedAcceptanceByNominee() public {
        require(token.defaultAdminDelay() == 1 days, "Administrator transfer must have one-day delay");
        uint256 startedAt = block.timestamp;
        token.beginDefaultAdminTransfer(NEXT_ADMIN);
        (address nominee, uint48 schedule) = token.pendingDefaultAdmin();
        require(nominee == NEXT_ADMIN, "Wrong administrator nominee");
        require(schedule == startedAt + 1 days, "Transfer delay must not be shortened");
        require(token.defaultAdmin() == address(this), "Nomination must not transfer authority");

        vm.expectRevert(abi.encodeWithSignature("AccessControlEnforcedDefaultAdminDelay(uint48)", schedule));
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();
        vm.warp(uint256(schedule));
        vm.expectRevert(abi.encodeWithSignature("AccessControlEnforcedDefaultAdminDelay(uint48)", schedule));
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();

        vm.warp(uint256(schedule) + 1);
        vm.expectRevert(abi.encodeWithSignature("AccessControlInvalidDefaultAdmin(address)", ALICE));
        vm.prank(ALICE);
        token.acceptDefaultAdminTransfer();
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();

        require(token.defaultAdmin() == NEXT_ADMIN, "Nominee must become administrator after acceptance");
        require(!token.hasRole(ADMIN_ROLE, address(this)), "Old administrator must lose authority");
        _expectUnauthorized(address(this), ADMIN_ROLE);
        token.grantRole(MINTER_ROLE, MINTER);
        vm.prank(NEXT_ADMIN);
        token.grantRole(MINTER_ROLE, MINTER);
        require(token.hasRole(MINTER_ROLE, MINTER), "New administrator must control operational roles");
    }

    function testAdministratorCanCancelPendingTransfer() public {
        token.beginDefaultAdminTransfer(NEXT_ADMIN);
        (, uint48 schedule) = token.pendingDefaultAdmin();
        token.cancelDefaultAdminTransfer();
        vm.warp(uint256(schedule) + 1);
        vm.expectRevert(abi.encodeWithSignature("AccessControlInvalidDefaultAdmin(address)", NEXT_ADMIN));
        vm.prank(NEXT_ADMIN);
        token.acceptDefaultAdminTransfer();
        require(token.defaultAdmin() == address(this), "Cancelled transfer must preserve administrator");
    }

    function testAdministratorCannotBypassTransferDelayWithDirectRoleGrant() public {
        vm.expectRevert(abi.encodeWithSignature("AccessControlEnforcedDefaultAdminRules()"));
        token.grantRole(ADMIN_ROLE, NEXT_ADMIN);
        require(token.defaultAdmin() == address(this), "Direct grant must not change administrator");
    }

    function testDeploymentRequiresNonzeroAdministrator() public {
        vm.expectRevert(abi.encodeWithSignature("AccessControlInvalidDefaultAdmin(address)", address(0)));
        new MXNTTestnet(address(0));
    }

    function testDeploymentAllowedOnBaseSepolia() public {
        vm.chainId(84532);
        MXNTTestnet testnetToken = new MXNTTestnet(NEXT_ADMIN);
        require(testnetToken.defaultAdmin() == NEXT_ADMIN, "Base Sepolia deployment must use selected administrator");
        require(testnetToken.totalSupply() == 0, "Base Sepolia deployment must not issue tokens");
    }

    function testDeploymentRejectsMainnetsAndUnsupportedTestnets() public {
        uint256[4] memory unsupportedChains = [uint256(1), 8453, 137, 11155111];
        for (uint256 i = 0; i < unsupportedChains.length; i++) {
            uint256 chainId = unsupportedChains[i];
            vm.chainId(chainId);
            vm.expectRevert(abi.encodeWithSelector(MXNTTestnet.UnsupportedChain.selector, chainId));
            new MXNTTestnet(address(this));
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

        require(token.balanceOf(ALICE) == amount - transferred, "Fuzz transfer must debit exactly");
        require(token.balanceOf(EXTERNAL_WALLET) == transferred - burned, "Fuzz burn must debit exactly");
        require(token.totalSupply() == amount - burned, "Only burned units may leave supply");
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
