let cart = []

const modalCarrito = document.getElementById('cart-modal')
const btnAbrirCarrito = document.getElementById('btn-open-cart')
const btnCerrarCarrito = document.getElementById('btn-close-cart')

function abrirModalCarrito() {
	if (modalCarrito) {
		renderCart()
		modalCarrito.style.display = 'block'
	}
}

function cerrarModalCarrito() {
	if (modalCarrito) {
		modalCarrito.style.display = 'none'
	}
}

btnAbrirCarrito?.addEventListener('click', abrirModalCarrito)
btnCerrarCarrito?.addEventListener('click', cerrarModalCarrito)
modalCarrito?.addEventListener('click', e => {
	if (e.target === modalCarrito) cerrarModalCarrito()
})

// Sincroniza cualquier acción del carrito con $_SESSION['carrito'] en PHP
async function sincronizarCarritoPHP(payload = {accion: 'obtener'}) {
	try {
		//PARA MI
		inspeccionarPaquete(`ENVÍO JS -> carrito.php (${payload.accion})`, payload)

		const res = await fetch('carrito.php', {
			method: 'POST',
			headers: {'Content-Type': 'application/json'},
			body: JSON.stringify(payload),
		})
		const data = await res.json()

		//PARA MI
		inspeccionarPaquete(`RESPUESTA carrito.php -> JS (${payload.accion})`, data)

		if (data.status === 'ok') {
			cart = data.carrito

			//PARA MI
			console.log('🛒 Estado actual de cart en JS:')
			console.table(cart)

			actualizarContadorCarrito()
			renderCart()
		} else if (payload.accion !== 'obtener') {
			alert(data.mensaje)
		}
	} catch (error) {
		console.error('Error sincronizando carrito con PHP:', error)
	}
}

async function agregarAlCarrito(carta, abrirModal = true) {
	if (!carta) return
	await sincronizarCarritoPHP({accion: 'agregar', carta: carta})
	if (abrirModal) abrirModalCarrito()
}

async function cambiarCantidadCarrito(cartaId, delta) {
	await sincronizarCarritoPHP({accion: 'cantidad', id: cartaId, delta: delta})
}

async function eliminarDelCarrito(cartaId) {
	await sincronizarCarritoPHP({accion: 'eliminar', id: cartaId})
}

function actualizarContadorCarrito() {
	const countEl = document.getElementById('cart-count')
	if (countEl) {
		const totalItems = cart.reduce((sum, item) => sum + item.cantidad, 0)
		countEl.textContent = totalItems
	}
}

function renderCart() {
	const container = document.getElementById('cart-items-container')
	const totalEl = document.getElementById('cart-total-price')
	if (!container || !totalEl) return

	container.innerHTML = ''

	if (cart.length === 0) {
		container.innerHTML = '<p style="text-align: center; color: #aaa;">Tu carrito está vacío.</p>'
		totalEl.textContent = '0.00'
		return
	}

	let total = 0

	cart.forEach(item => {
		const subtotal = item.price * item.cantidad
		total += subtotal

		const row = document.createElement('div')
		row.style.cssText = 'display: flex; align-items: center; justify-content: space-between; background: rgba(255,255,255,0.06); padding: 10px 12px; border-radius: 8px; gap: 10px;'

		row.innerHTML = `
			<div style="display: flex; align-items: center; gap: 10px; flex: 1;">
				<img src="${item.image}" alt="${item.name}" style="width: 42px; height: 58px; object-fit: contain; border-radius: 4px;" />
				<div>
					<p style="font-weight: bold; margin: 0; font-size: 0.95rem;">${item.name}</p>
					<p style="font-size: 0.85rem; color: #54b26e; margin: 2px 0 0 0;">$${item.price.toFixed(2)} c/u</p>
				</div>
			</div>

			<div style="display: flex; align-items: center; gap: 6px;">
				<button type="button" onclick="cambiarCantidadCarrito('${item.id}', -1)" style="width: 26px; height: 26px; border-radius: 6px; border: none; background: #333; color: white; cursor: pointer; font-weight: bold;">-</button>
				<span style="min-width: 20px; text-align: center; font-weight: bold;">${item.cantidad}</span>
				<button type="button" onclick="cambiarCantidadCarrito('${item.id}', 1)" style="width: 26px; height: 26px; border-radius: 6px; border: none; background: #333; color: white; cursor: pointer; font-weight: bold;">+</button>
			</div>

			<div style="min-width: 65px; text-align: right; font-weight: bold; color: #fff;">
				$${subtotal.toFixed(2)}
			</div>

			<button type="button" onclick="eliminarDelCarrito('${item.id}')" style="background: none; border: none; color: #e74c3c; font-size: 1.2rem; cursor: pointer;" title="Quitar">&times;</button>
		`

		container.appendChild(row)
	})

	totalEl.textContent = total.toFixed(2)
}

async function comprarCarrito() {
	if (cart.length === 0) {
		alert('El carrito está vacío.')
		return
	}

	try {
		//PARA MI
		console.log('💳 Iniciando compra. Carrito antes de enviar:', structuredClone(cart))

		const res = await fetch('inventario.php', {method: 'POST'})
		const data = await res.json()

		//PARA MI
		inspeccionarPaquete('RESPUESTA inventario.php -> JS (Compra)', data)

		if (data.status === 'ok') {
			player.money = parseFloat(data.nuevoSaldo)

			cart.forEach(item => {
				for (let i = 0; i < item.cantidad; i++) {
					player.inventory.push({
						id: item.id,
						name: item.name,
						image: item.image,
						rarity: item.rarity,
						type: item.type,
						basePrice: item.basePrice,
					})
				}
			})

			//PARA MI
			console.log('🎒 Inventario actualizado en JS (total cartas:', player.inventory.length, '):')
			console.table(player.inventory)

			cart = []
			actualizarContadorCarrito()
			renderCart()
			updateUI()
			if (typeof renderPlayerCollection === 'function') {
				renderPlayerCollection()
			}
			cerrarModalCarrito()

			alert(data.mensaje)
		} else {
			alert(data.mensaje)
		}
	} catch (error) {
		console.error('Error al comprar:', error)
		alert('Error de conexión al procesar la compra.')
	}
}

document.getElementById('btn-clear-cart')?.addEventListener('click', () => {
	sincronizarCarritoPHP({accion: 'vaciar'})
})

document.getElementById('btn-checkout-cart')?.addEventListener('click', comprarCarrito)

// Al cargar la página, recuperamos lo que hubiera en $_SESSION['carrito']
document.addEventListener('DOMContentLoaded', () => {
	sincronizarCarritoPHP({accion: 'obtener'})
})

//Esta funcion es para mi para ver que tengo en cada parte
function inspeccionarPaquete(etiqueta, datos) {
	console.group(`📦 ${etiqueta}`)
	console.log('1️⃣ JSON en texto plano (como viaja por red):', JSON.stringify(datos))
	console.log('2️⃣ Objeto/Array desplegable:', datos)

	// Si es un array o un objeto con propiedades, mostramos sus tipos
	const muestra = Array.isArray(datos) ? datos[0] : datos
	if (muestra && typeof muestra === 'object') {
		const tipos = {}
		for (const clave in muestra) {
			const val = muestra[clave]
			tipos[clave] = {
				valor: val,
				tipo_JS: Array.isArray(val) ? 'array' : typeof val,
			}
		}
		console.log('3️⃣ Tipos de dato de cada campo:')
		console.table(tipos)
	}
	console.groupEnd()
}
