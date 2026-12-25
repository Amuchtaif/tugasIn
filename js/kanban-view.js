/**
 * TugasIn - Kanban View Component
 * Drag-and-drop kanban board with dynamic status columns, in-column reordering,
 * empty column dropping, and mobile touch support.
 */

const _kanbanTimeFmt = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit' });
const _kanbanDateFmt = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short' });
const _kanbanEscapeMap = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

class KanbanView {
  constructor(containerId, store) {
    this.container = document.getElementById(containerId);
    this.store = store;
    this.draggedTaskId = null;
    this.preventClick = false;
    this.touchData = null;
    this._renderCtx = null;
    window.kanbanView = this;
  }

  render(tasks, context = {}) {
    if (!this.container) return;
    this.currentContext = context || {};

    // Global statuses apply across every project, course, and view
    const statuses = this.store.getStatuses();
    const courseMap = new Map((this.store.data.courses || []).map(c => [c.id, c]));
    const projectMap = new Map((this.store.data.projects || []).map(p => [p.id, p]));
    const statusMap = new Map(statuses.map(s => [s.id, s]));
    const todayStr = new Date().toDateString();
    const tasksByStatus = new Map();
    statuses.forEach(s => tasksByStatus.set(s.id, []));
    (tasks || []).forEach(t => {
      if (tasksByStatus.has(t.status_id)) tasksByStatus.get(t.status_id).push(t);
    });
    this._renderCtx = { courseMap, projectMap, statusMap, todayStr };

    let html = '<div class="kanban-board">';

    statuses.forEach(status => {
      // Sort tasks by sequential urutan
      const colTasks = (tasksByStatus.get(status.id) || [])
        .sort((a, b) => (Number(a.urutan) || 0) - (Number(b.urutan) || 0));

      html += `
        <div class="kanban-column" 
             data-status-id="${status.id}"
             ondragover="window.kanbanView.handleDragOver(event)"
             ondrop="window.kanbanView.handleDrop(event, '${status.id}')">
          <div class="kanban-col-header">
            <div class="kanban-col-title">
              <span>${this.escapeHtml(status.nama)}</span>
              <span class="kanban-col-count">${colTasks.length}</span>
            </div>
            <div style="display: flex; gap: 4px; align-items: center;">
              <button type="button" class="btn btn-ghost btn-icon-sm" onclick="window.app.editStatusPrompt('${this.escapeHtml(status.id)}')" title="Ubah Nama Kolom" aria-label="Ubah Nama Kolom">
                <i class="fa-solid fa-pen"></i>
              </button>
              ${statuses.length > 1 ? `
                <button class="btn btn-ghost btn-icon-sm" onclick="window.app.deleteStatusConfirm('${status.id}')" title="Hapus Kolom">
                  <i class="fa-solid fa-xmark"></i>
                </button>
              ` : ''}
            </div>
          </div>

          <div class="kanban-card-list" 
               data-status-id="${status.id}"
               ondragover="window.kanbanView.handleDragOver(event)"
               ondragleave="window.kanbanView.handleDragLeave(event)"
               ondrop="window.kanbanView.handleDrop(event, '${status.id}')">
      `;

      colTasks.forEach(task => {
        html += this.renderCard(task);
      });

      html += `
          </div>
          <button class="kanban-add-card-btn" onclick="window.app.openQuickAddModalWithStatus('${status.id}')">
            <i class="fa-solid fa-plus"></i> Tambah task di sini
          </button>
        </div>
      `;
    });

    // Add new status column button (global across every course and project)
    html += `
      <button class="kanban-add-col-btn" onclick="window.app.addNewStatusPrompt()">
        <i class="fa-solid fa-plus"></i> Tambah Kolom Status
      </button>
    `;

    html += '</div>';
    this.container.innerHTML = html;
  }

  renderCard(task) {
    const ctx = this._renderCtx;
    const course = task.course_id ? (ctx ? ctx.courseMap.get(task.course_id) : this.store.getCourse(task.course_id)) : null;
    const project = task.project_id ? (ctx ? ctx.projectMap.get(task.project_id) : this.store.getProject(task.project_id)) : null;
    const isOverdue = this.store.isTaskOverdue(task);
    const status = ctx ? ctx.statusMap.get(task.status_id) : this.store.getStatus(task.status_id);
    const isCompleted = status ? status.apakah_selesai : false;

    // Subtasks counter
    let subtasksHtml = '';
    if (task.subtasks && task.subtasks.length > 0) {
      const total = task.subtasks.length;
      const completed = task.subtasks.filter(s => s.selesai).length;
      subtasksHtml = `<span class="subtask-counter-pill"><i class="fa-solid fa-list-check" style="font-size: 0.72rem;"></i> ${completed}/${total}</span>`;
    }

    // Deadline
    let deadlineHtml = '';
    if (task.deadline) {
      const d = new Date(task.deadline);
      const todayStr = ctx ? ctx.todayStr : new Date().toDateString();
      const isToday = d.toDateString() === todayStr;
      const timeStr = _kanbanTimeFmt.format(d);
      const dateStr = _kanbanDateFmt.format(d);
      const label = isToday ? `Hari ini ${timeStr}` : `${dateStr} ${timeStr}`;

      deadlineHtml = `
        <span class="mono-label ${isOverdue ? 'overdue' : ''}" style="${isOverdue ? 'color: var(--color-danger); font-weight: 600;' : ''}">
          <i class="fa-regular fa-clock" style="font-size: 0.72rem;"></i> ${label}
        </span>
      `;
    }

    const prio = (task.prioritas || 'sedang').toLowerCase();
    const validPrios = ['mendesak', 'tinggi', 'sedang', 'rendah'];
    const prioClass = `priority-${validPrios.includes(prio) ? prio : 'sedang'}`;

    // Attachments counter
    let attachmentsHtml = '';
    if (task.attachments && task.attachments.length > 0) {
      attachmentsHtml = `<span class="attachment-pill" title="${task.attachments.length} lampiran gambar"><i class="fa-solid fa-image" style="font-size: 0.72rem;"></i> ${task.attachments.length}</span>`;
    }

    return `
      <div class="kanban-card" 
           draggable="true" 
           data-task-id="${this.escapeHtml(task.id)}"
           data-status-id="${this.escapeHtml(task.status_id)}"
           ondragstart="window.kanbanView.handleDragStart(event, '${this.escapeHtml(task.id)}')"
           ondragend="window.kanbanView.handleDragEnd(event)"
           ontouchstart="window.kanbanView.handleTouchStart(event, '${this.escapeHtml(task.id)}')"
           ontouchmove="window.kanbanView.handleTouchMove(event)"
           ontouchend="window.kanbanView.handleTouchEnd(event)"
           ontouchcancel="window.kanbanView.handleTouchCancel(event)"
           onclick="window.kanbanView.handleCardClick(event, '${this.escapeHtml(task.id)}')">
        
        <div class="kanban-card-header">
          ${course ? `
            <span class="course-badge" style="border-left: 2px solid ${this.escapeHtml(course.warna || 'var(--color-border)')}">
              <i class="fa-solid fa-${this.escapeHtml(course.ikon || 'book')}" style="font-size: 0.72rem; margin-right: 3px;"></i>
              ${this.escapeHtml(course.kode)}
            </span>
          ` : (project ? `
            <span class="project-badge" style="border-left: 2px solid var(--color-tertiary); background: var(--control-option-selected-bg); padding: 2px 6px; border-radius: 4px; font-size: 0.72rem; font-weight: 500; color: var(--color-tertiary); display: inline-flex; align-items: center; gap: 4px;">
              <i class="fa-solid fa-rocket" style="font-size: 0.68rem;"></i>
              ${this.escapeHtml(project.nama.length > 16 ? project.nama.substring(0, 14) + '...' : project.nama)}
            </span>
          ` : '<span class="mono-label">Umum</span>')}

          <span class="priority-badge ${prioClass}">
            <span class="priority-dot"></span>
            ${this.escapeHtml(task.prioritas || 'Sedang')}
          </span>
        </div>

        <div class="kanban-card-title ${isCompleted ? 'completed' : ''}">
          ${this.escapeHtml(task.judul)}
        </div>

        <div class="kanban-card-footer">
          <div>${deadlineHtml}</div>
          <div style="display: flex; gap: 4px; align-items: center;">
            ${attachmentsHtml}
            ${subtasksHtml}
          </div>
        </div>
      </div>
    `;
  }

  // Calculate drop position among sibling cards based on clientY
  getDropIndex(listEl, clientY) {
    if (!listEl) return { index: 0, beforeCard: null };
    const cards = Array.from(listEl.querySelectorAll('.kanban-card:not(.dragging)'));
    for (let i = 0; i < cards.length; i++) {
      const box = cards[i].getBoundingClientRect();
      const mid = box.top + box.height / 2;
      if (clientY < mid) {
        return { index: i, beforeCard: cards[i] };
      }
    }
    return { index: cards.length, beforeCard: null };
  }

  updateDropIndicator(listEl, beforeCard) {
    if (!listEl) return;
    let indicator = document.getElementById('kanban-drop-indicator');
    if (!indicator) {
      indicator = document.createElement('div');
      indicator.id = 'kanban-drop-indicator';
      indicator.className = 'kanban-drop-indicator';
    }
    if (beforeCard && beforeCard.parentNode === listEl) {
      listEl.insertBefore(indicator, beforeCard);
    } else {
      listEl.appendChild(indicator);
    }
  }

  removeDropIndicator() {
    const ind = document.getElementById('kanban-drop-indicator');
    if (ind) ind.remove();
  }

  // --- HTML5 Desktop Drag and Drop Handlers ---
  handleDragStart(event, taskId) {
    this.draggedTaskId = taskId;
    this.preventClick = true;
    if (event.dataTransfer) {
      event.dataTransfer.setData('text/plain', taskId);
      event.dataTransfer.effectAllowed = 'move';
    }
    const cardEl = event.currentTarget || event.target.closest('.kanban-card');
    if (cardEl) {
      setTimeout(() => cardEl.classList.add('dragging'), 0);
    }
  }

  handleDragEnd(event) {
    const cardEl = event.target.closest('.kanban-card');
    if (cardEl) cardEl.classList.remove('dragging');
    this.draggedTaskId = null;
    this.removeDropIndicator();
    document.querySelectorAll('.kanban-card-list').forEach(el => el.classList.remove('drag-over'));
    // Keep preventClick true briefly so subsequent click event does not open detail modal
    setTimeout(() => {
      this.preventClick = false;
    }, 150);
  }

  handleDragOver(event) {
    event.preventDefault();
    if (event.dataTransfer) {
      event.dataTransfer.dropEffect = 'move';
    }

    const colEl = event.target.closest('.kanban-column');
    if (!colEl) return;
    const listEl = colEl.querySelector('.kanban-card-list');
    if (!listEl) return;

    document.querySelectorAll('.kanban-card-list').forEach(el => {
      if (el !== listEl) el.classList.remove('drag-over');
    });
    listEl.classList.add('drag-over');

    const { beforeCard } = this.getDropIndex(listEl, event.clientY);
    this.updateDropIndicator(listEl, beforeCard);
  }

  handleDragLeave(event) {
    const colEl = event.target.closest('.kanban-column');
    if (colEl && !colEl.contains(event.relatedTarget)) {
      const listEl = colEl.querySelector('.kanban-card-list');
      if (listEl) listEl.classList.remove('drag-over');
    }
  }

  resolveDropStatus(taskId, targetStatusId) {
    return targetStatusId || null;
  }

  handleDrop(event, fallbackStatusId) {
    event.preventDefault();
    event.stopPropagation();
    this.removeDropIndicator();
    document.querySelectorAll('.kanban-card-list').forEach(el => el.classList.remove('drag-over'));

    const colEl = event.target.closest('.kanban-column');
    const targetStatusId = (colEl ? colEl.getAttribute('data-status-id') : null) || fallbackStatusId;
    const listEl = colEl ? colEl.querySelector('.kanban-card-list') : null;

    const taskId = (event.dataTransfer && event.dataTransfer.getData('text/plain')) || this.draggedTaskId;

    if (taskId && targetStatusId) {
      const finalStatusId = this.resolveDropStatus(taskId, targetStatusId);
      if (finalStatusId) {
        const dropIndex = listEl ? this.getDropIndex(listEl, event.clientY).index : 0;
        this.store.reorderTask(taskId, finalStatusId, dropIndex);
      }
    }

    this.draggedTaskId = null;
    setTimeout(() => {
      this.preventClick = false;
    }, 150);
  }

  handleCardClick(event, taskId) {
    if (this.preventClick) {
      event.stopPropagation();
      event.preventDefault();
      return;
    }
    window.app.openTaskDetail(taskId);
  }

  // --- Mobile Touch Drag and Drop Handlers ---
  handleTouchStart(event, taskId) {
    if (event.touches.length !== 1) return;
    const touch = event.touches[0];
    const cardEl = event.currentTarget || event.target.closest('.kanban-card');
    this.touchData = {
      taskId,
      cardEl,
      startX: touch.clientX,
      startY: touch.clientY,
      isDragging: false,
      clone: null
    };
  }

  handleTouchMove(event) {
    if (!this.touchData) return;
    const touch = event.touches[0];
    const dx = touch.clientX - this.touchData.startX;
    const dy = touch.clientY - this.touchData.startY;

    // 8px movement threshold to activate touch drag
    if (!this.touchData.isDragging && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) {
      this.touchData.isDragging = true;
      this.preventClick = true;
      this.touchData.cardEl.classList.add('dragging');

      // Create floating touch ghost element
      const rect = this.touchData.cardEl.getBoundingClientRect();
      const clone = this.touchData.cardEl.cloneNode(true);
      clone.id = 'touch-drag-clone';
      clone.style.position = 'fixed';
      clone.style.width = `${rect.width}px`;
      clone.style.left = `${touch.clientX - rect.width / 2}px`;
      clone.style.top = `${touch.clientY - 30}px`;
      clone.style.zIndex = '10000';
      clone.style.pointerEvents = 'none';
      clone.style.opacity = '0.92';
      clone.style.transform = 'scale(1.03) rotate(2deg)';
      clone.style.boxShadow = '0 16px 32px rgba(0, 0, 0, 0.22)';
      document.body.appendChild(clone);
      this.touchData.clone = clone;
    }

    if (this.touchData.isDragging) {
      // Prevent browser scroll while dragging
      if (event.cancelable) event.preventDefault();

      if (this.touchData.clone) {
        const rect = this.touchData.cardEl.getBoundingClientRect();
        this.touchData.clone.style.left = `${touch.clientX - rect.width / 2}px`;
        this.touchData.clone.style.top = `${touch.clientY - 30}px`;
      }

      // Detect drop target column under finger
      const targetEl = document.elementFromPoint(touch.clientX, touch.clientY);
      const column = targetEl?.closest('.kanban-column');
      document.querySelectorAll('.kanban-card-list').forEach(l => l.classList.remove('drag-over'));
      if (column) {
        const list = column.querySelector('.kanban-card-list');
        if (list) {
          list.classList.add('drag-over');
          const { beforeCard } = this.getDropIndex(list, touch.clientY);
          this.updateDropIndicator(list, beforeCard);
        }
      }
    }
  }

  handleTouchEnd(event) {
    if (!this.touchData) return;

    if (this.touchData.isDragging) {
      const touch = event.changedTouches[0];
      const targetEl = document.elementFromPoint(touch.clientX, touch.clientY);
      const column = targetEl?.closest('.kanban-column');
      if (column) {
        const statusId = column.getAttribute('data-status-id');
        const finalStatusId = this.resolveDropStatus(this.touchData.taskId, statusId);
        if (finalStatusId) {
          const list = column.querySelector('.kanban-card-list');
          const dropIndex = list ? this.getDropIndex(list, touch.clientY).index : 0;
          this.store.reorderTask(this.touchData.taskId, finalStatusId, dropIndex);
        }
      }
    }

    if (this.touchData.clone) this.touchData.clone.remove();
    if (this.touchData.cardEl) this.touchData.cardEl.classList.remove('dragging');
    this.removeDropIndicator();
    document.querySelectorAll('.kanban-card-list').forEach(l => l.classList.remove('drag-over'));
    this.touchData = null;

    setTimeout(() => {
      this.preventClick = false;
    }, 200);
  }

  handleTouchCancel() {
    if (this.touchData) {
      if (this.touchData.clone) this.touchData.clone.remove();
      if (this.touchData.cardEl) this.touchData.cardEl.classList.remove('dragging');
      this.removeDropIndicator();
      document.querySelectorAll('.kanban-card-list').forEach(l => l.classList.remove('drag-over'));
      this.touchData = null;
    }
    this.preventClick = false;
  }

  escapeHtml(str) {
    if (!str) return '';
    return String(str).replace(/[&<>"']/g, ch => _kanbanEscapeMap[ch]);
  }
}

window.KanbanView = KanbanView;
