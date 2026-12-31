<?php
/**
 *
 * Adyen Payment module (https://www.adyen.com/)
 *
 * Copyright (c) 2023 Adyen N.V. (https://www.adyen.com/)
 * See LICENSE.txt for license details.
 *
 * Author: Adyen <magento@adyen.com>
 */

namespace Adyen\Payment\Test\Unit\Model\Api;

use Adyen\Payment\Helper\StateData;
use Adyen\Payment\Model\Api\GuestAdyenStateData;
use Adyen\Payment\Model\Api\MaskedCartResolver;
use Adyen\Payment\Test\Unit\AbstractAdyenTestCase;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

#[AllowMockObjectsWithoutExpectations]
class GuestAdyenStateDataTest extends AbstractAdyenTestCase
{
    private GuestAdyenStateData $guestAdyenStateDataModel;
    private StateData|MockObject $stateDataHelperMock;
    private MaskedCartResolver|MockObject $resolver;

    protected function setUp(): void
    {
        $this->resolver = $this->createMock(MaskedCartResolver::class);
        $this->stateDataHelperMock = $this->createMock(StateData::class);

        $this->guestAdyenStateDataModel = new GuestAdyenStateData(
            $this->stateDataHelperMock,
            $this->resolver
        );
    }

    public function testSaveSuccessful()
    {
        $stateData = '{"stateData":"dummyData"}';
        $cartId = 'ABC123456789';

        $this->resolver->expects($this->once())->method('resolve')->with($cartId)
            ->willReturn($this->createQuoteMockWithId(15));

        $stateDataMock = $this->createMock(\Adyen\Payment\Model\StateData::class);
        $stateDataMock->method('getEntityId')->willReturn(1);

        $this->stateDataHelperMock->expects($this->once())->method('saveStateData')
            ->with($stateData, 15)->willReturn($stateDataMock);

        $this->assertSame(1, $this->guestAdyenStateDataModel->save($stateData, $cartId));
    }

    public function testRemoveSuccessful()
    {
        $stateDataId = 1;
        $cartId = 'ABC123456789';

        $this->resolver->expects($this->once())->method('resolve')->with($cartId)
            ->willReturn($this->createQuoteMockWithId(15));

        $this->stateDataHelperMock->expects($this->once())->method('removeStateData')
            ->with($stateDataId, 15)->willReturn(true);
        $this->assertTrue($this->guestAdyenStateDataModel->remove($stateDataId, $cartId));
    }

    public function testRejectsRemovalBeforeChangingState(): void
    {
        $this->resolver->expects($this->once())->method('resolve')->with('masked')
            ->willThrowException(new NoSuchEntityException());
        $this->stateDataHelperMock->expects($this->never())->method('removeStateData');

        $this->expectException(NoSuchEntityException::class);
        $this->guestAdyenStateDataModel->remove(1, 'masked');
    }

    public function testSaveException()
    {
        $this->expectException(InputException::class);

        $stateData = '{"stateData":"dummyData"}';
        $cartId = '';

        $this->resolver->expects($this->once())->method('resolve')->with($cartId)
            ->willThrowException(new NoSuchEntityException());
        $this->stateDataHelperMock->expects($this->never())->method('saveStateData');

        $this->guestAdyenStateDataModel->save($stateData, $cartId);
    }
}
