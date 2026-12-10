'use strict';

const form = document.querySelector('#filters');
const categories = document.querySelector('#categories');
const results = document.querySelector('#results');
const statusText = document.querySelector('#status');
const details = document.querySelector('#details');

let latestSearch = 0;
let latestDetail = 0;

// Ask the Catalog API for data using the team's shared fetch helper.
async function getCatalog(path) {
    const response = await apiFetch('/api/catalog/' + path);

    // The shared helper displays a banner for network errors and 503s.
    if (!response) return null;

    if (!response.ok) {
        const message = response.status === 404
            ? 'Product could not be found.'
            : 'Could not load the catalog.';
        showBanner(message);
        return null;
    }

    try {
        return await response.json();
    } catch {
        showBanner('Could not read the catalog response. Please try again.');
        return null;
    }
}

// Fill the category dropdown when the page opens.
async function loadCategories() {
    const body = await getCatalog('categories');
    if (!body) return;

    for (const category of body.data) {
        categories.add(new Option(category.name, category.id));
    }
}

// Clicking a product loads its price and stock.
async function showDetails(id) {
    const request = ++latestDetail;
    details.replaceChildren();

    const product = await getCatalog('products/' + id);
    if (!product || request !== latestDetail) return;

    const heading = document.createElement('h2');
    heading.textContent = product.name;

    const summary = document.createElement('p');
    summary.textContent =
        'Price: $' + product.price.toFixed(2) + ' · In stock: ' + product.stock;

    details.append(heading, summary);
    const addBtn = document.createElement('button');
addBtn.type = 'button';
addBtn.textContent = 'Add to cart';
addBtn.addEventListener('click', async () => {
    const res = await apiFetch('/api/cart', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ product_id: id, qty: 1 })
    });
    if (!res) return;
    if (res.status === 201) statusText.textContent = 'Added to cart.';
    else if (res.status === 401) window.location.href = '/auth/login.html';
    else showBanner('Could not add to cart.');
});
details.append(addBtn);
}

// Load the product list using the current search text and category.
async function searchProducts() {
    const request = ++latestSearch;
    latestDetail++;
    hideBanner();
    results.replaceChildren();
    details.replaceChildren();
    statusText.textContent = 'Loading products…';

    const params = new URLSearchParams(new FormData(form));
    if (!params.get('q')) params.delete('q');
    if (!params.get('category_id')) params.delete('category_id');

    const query = params.toString();
    const path = query ? 'products?' + query : 'products';
    const body = await getCatalog(path);

    // A newer search takes priority if responses arrive out of order.
    if (request !== latestSearch) return;

    statusText.textContent = '';
    if (!body) return;

    if (body.data.length === 0) {
        statusText.textContent = 'No matching products.';
        return;
    }

    for (const product of body.data) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = product.name;
        button.addEventListener('click', () => showDetails(product.id));

        const item = document.createElement('li');
        item.append(button, ' $' + product.price.toFixed(2));
        results.append(item);
    }
}

form.addEventListener('submit', event => {
    event.preventDefault();
    searchProducts();
});

loadCategories();
searchProducts();