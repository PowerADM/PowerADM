import { Controller } from '@hotwired/stimulus';

export default class extends Controller {

	connect() {
		this.element.querySelectorAll('select[name="type"]').forEach(select =>
			select.dispatchEvent(new Event('change'))
		);
	}

	getZone() {
		return this.element.dataset.zone;
	}

	getZoneType() {
		return this.element.dataset.zoneType;
	}

	addRecord(event) {
		event.preventDefault();
		let data = new FormData(event.target);

		let body = {
			zone: this.getZone(),
			zoneType: this.getZoneType(),
			record: this.prepareRecord(data)
		}

		this.sendRequest('POST', body);
	}

	deleteRecord(event) {
		event.preventDefault();
		let record = event.currentTarget.dataset.record;

		let body = {
			zone: this.getZone(),
			zoneType: this.getZoneType(),
			record: JSON.parse(record)
		}

		this.sendRequest('DELETE', body);
	}

	updateRecord(event) {
		event.preventDefault();
		let form = event.target;
		let data = new FormData(form);
		let record = JSON.parse(form.dataset.record);

		let body = {
			zone: this.getZone(),
			zoneType: this.getZoneType(),
			record: this.prepareRecord(data),
			old_record: record
		}

		this.sendRequest('PUT', body);
	}

	async sendRequest(method, body) {
		try {
			const response = await fetch(this.element.dataset.recordUrl, {
				method,
				redirect: 'error',
				headers: {
					'Content-Type': 'application/json',
					'X-CSRF-Token': this.element.dataset.csrfToken,
				},
				body: JSON.stringify(body),
			});
			if (response.status === 204) {
				window.location.reload();
				return;
			}
			if (response.headers.get('Content-Type')?.includes('application/json')) {
				const { error } = await response.json();
				if (error) {
					alert(error);
					return;
				}
			}
		} catch {
			// A connection failure can leave the outcome unknown.
		}
		alert('Could not confirm the record change. Reload the page before retrying.');
	}

	editRecord(event) {
		event.preventDefault();
		let target = event.currentTarget;
		let record = JSON.parse(target.dataset.record);
		let modal = target.dataset.bsTarget;
		let form = document.querySelector(modal).querySelector('form');
		form.dataset.record = JSON.stringify(record);
		form.querySelector('select[name="type"]').value = record.type;
		form.querySelector('select[name="type"]').dispatchEvent(new Event('change'));
		form.querySelector('input[name="name"]').value = record.displayName || record.name;
		form.querySelector('input[name="ttl"]').value = record.ttl;
		form.querySelector('textarea[name="comment"]').value = record.comment ?? '';
		switch (record.type) {
			case 'A':
			case 'AAAA':
			case 'ALIAS':
			case 'CNAME':
			case 'NS':
			case 'PTR':
				form.querySelector('input[name="target"]').value = record.content;
				break;
			case 'CAA':
				[record.flag, record.tag, record.content] = record.content.split(' ');
				form.querySelector('input[name="flag"]').value = record.flag;
				form.querySelector('input[name="tag"]').value = record.tag;
				form.querySelector('input[name="content"]').value = record.content.replace(/^"+|"+$/g, '');
				break;
			case 'MX':
				[record.priority, record.target] = record.content.split(' ');
				form.querySelector('input[name="priority"]').value = record.priority;
				form.querySelector('input[name="target"]').value = record.target;
				break;
			case 'SRV':
				[record.priority, record.weight, record.port, record.target] = record.content.split(' ');
				form.querySelector('input[name="priority"]').value = record.priority;
				form.querySelector('input[name="weight"]').value = record.weight;
				form.querySelector('input[name="port"]').value = record.port;
				form.querySelector('input[name="target"]').value = record.target;
				break;
			case 'SSHFP':
				[record.class, record.algo, record.content] = record.content.replace(/^"+|"+$/g, '').split(' ');
				form.querySelector('input[name="class"]').value = record.class;
				form.querySelector('input[name="algo"]').value = record.algo;
				form.querySelector('input[name="content"]').value = record.content;
				break;
			case 'TLSA':
				[record.usage, record.selector, record.matching_type, record.content] = record.content.replace(/^"+|"+$/g, '').split(' ');
				form.querySelector('input[name="usage"]').value = record.usage;
				form.querySelector('input[name="selector"]').value = record.selector;
				form.querySelector('input[name="matching-type"]').value = record.matching_type;
				form.querySelector('input[name="content"]').value = record.content;
				break;
			case 'OPENPGPKEY':
			case 'TXT':
				form.querySelector('input[name="content"]').value = record.content.replace(/^"+|"+$/g, '');
				break;
			default:
				form.querySelector('input[name="content"]').value = record.content;
		}
	}

	prepareRecord(data) {
		let { type, name, ttl, target, flag, tag, priority, weight, port, content, algo, class: klass, usage, selector, 'matching-type': matchingType, comment } = Object.fromEntries(data.entries());

		let recordContent = "";
		switch (type) {
			case 'A':
			case 'AAAA':
			case 'ALIAS':
			case 'CNAME':
			case 'NS':
			case 'PTR':
				recordContent = target;
				break;
			case 'CAA':
				recordContent = `${flag} ${tag} "${content}"`;
				break;
			case 'MX':
				recordContent = `${priority} ${target}`;
				break;
			case 'SRV':
				recordContent = `${priority} ${weight} ${port} ${target}`;
				break;
			case 'SSHFP':
				recordContent = `${klass} ${algo} ${content}`;
				break;
			case 'TLSA':
				recordContent = `${usage} ${selector} ${matchingType} ${content}`;
				break;
			case 'OPENPGPKEY':
			case 'TXT':
				recordContent = `"${content}"`;
				break;
			default:
				recordContent = content;
		}

		let record = {
			type: type,
			name: name,
			ttl: ttl,
			content: recordContent,
			comment: comment
		}
		return record;
	}

	changeType(event) {
		let target = event.target;
		let type = target.value;
		let form = target.closest('form');
		let fields = ['flag', 'tag', 'class', 'algo', 'usage', 'selector', 'matching-type', 'priority', 'weight', 'port', 'content', 'target'];

		let showFields = {
			A: ['target'],
			AAAA: ['target'],
			ALIAS: ['target'],
			CAA: ['flag', 'tag', 'content'],
			CNAME: ['target'],
			MX: ['priority', 'target'],
			NS: ['target'],
			PTR: ['target'],
			SRV: ['priority', 'weight', 'port', 'target'],
			SSHFP: ['class', 'algo', 'content'],
			OPENPGPKEY: ['content'],
			TLSA: ['usage', 'selector', 'matching-type', 'content'],
			TXT: ['content']
		}[type] || ['content'];

		fields.forEach(field => {
			const group = form.querySelector(`#fg-${field}`);
			const input = group.querySelector('input');
			const visible = showFields.includes(field);
			group.classList.toggle('d-none', !visible);
			input.value = '';
			input.disabled = !visible;
			input.required = visible && !(field === 'content' && type === 'TXT');
		});
	}
}
