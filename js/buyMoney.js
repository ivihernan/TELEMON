document.addEventListener('DOMContentLoaded', () => {
	const paymentButtons = document.querySelectorAll('.payment-btn')
	const paymentSections = document.querySelectorAll('.payment-section')

	const openModalPocketImg = document.getElementById('open-modal-pocket')
	const modalBuyMoney = document.getElementById('buy-money')
	const btnCloseModal = document.getElementById('close-buy-money')

	if (openModalPocketImg) {
		openModalPocketImg.addEventListener('click', () => {
			modalBuyMoney.classList.remove('hidden')
		})
	}

	if (btnCloseModal) {
		btnCloseModal.addEventListener('click', () => {
			modalBuyMoney.classList.add('hidden')
		})
	}

	if (modalBuyMoney) {
		modalBuyMoney.addEventListener('click', event => {
			if (event.target === modalBuyMoney) {
				modalBuyMoney.classList.add('hidden')
			}
		})
	}

	// Lógica para cambiar entre métodos de pago
	paymentButtons.forEach(button => {
		button.addEventListener('click', () => {
			paymentButtons.forEach(btn => btn.classList.remove('active'))
			paymentSections.forEach(section => section.classList.add('hidden'))

			button.classList.add('active')
			const targetId = button.getAttribute('data-target')
			document.getElementById(targetId).classList.remove('hidden')
		})
	})
})
